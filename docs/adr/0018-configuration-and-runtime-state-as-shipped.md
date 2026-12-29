# ADR-0018: Deployment policy is config; runtime state lives on the rows it describes

- **Status:** accepted — supersedes ADR-0010
- **Date:** 2026-12-05

## Context

ADR-0010 drew the line between version-controlled configuration and operator-editable runtime
settings, and put the runtime half in a generic key/value table, `pandora_settings`: agent
enable/disable, the default agent, approval expiry windows, UI and notification preferences, budget
values and per-tenant overrides. It also promised a `pandora:doctor` command to validate
configuration at deploy time.

None of that runtime half was built as described. Measured against the code on this date:

- `pandora_settings` is migrated (`0001_01_01_000007`) and nothing in `src/` reads or writes it.
  There is no `Setting` model and no settings page; `pandora.settings.manage` gates only the
  `system` broadcast channel.
- **Budgets are configuration.** The conversation, agent, tenant and global spend limits are
  `pandora.budgets.*`. The run-scope limits are columns on the agent row.
- **Approval expiry is configuration** (`pandora.approvals.expires_after_minutes`).
- **Agent enable/disable is a column on the agent row** (`pandora_agents.enabled`), edited on the
  agent's page. There is no "default agent" anywhere: the installer deliberately creates none, and
  chat picks from the agents the user may use.
- **Notification recipients are configuration** (`pandora.automation.autonomy.notify`).
- There is no `pandora:doctor`. `pandora:status` reports installation state, the default provider
  and model, realtime, the control center and tenancy mode; it does not validate configuration.

What *did* ship is a different and, on reflection, better shape: an operator changes runtime
behaviour by editing the row the behaviour belongs to, through a page that authorizes and audits
that specific change. A generic key/value table would have needed its own validation, its own
tenancy rules and its own audit vocabulary for every key it held — a second, weaker copy of what
the typed rows already have.

## Decision

**1. `config/pandora.php` holds deployment policy, and only it.** Routes, guards, abilities,
tenancy bindings, queues, table prefix, provider connections, the model catalog and its prices,
registered tools and their resources, the tool policy class, workspace roots, MCP transports and
server exposure, spend budgets beyond the run, approval expiry and the risk-approval floor,
autonomy defaults and notification recipients, redaction keys, feature flags. Changing any of
these needs a code review and a deploy, which is the point.

**2. Runtime state lives on the typed row it describes, edited through its own page.** An agent's
enabled flag, instructions, models, fallback chain, iteration/tool/duration/context limits, token
and cost budgets and autonomy level are `pandora_agents` columns (fields an `AgentDefinition` class
declares win over database edits, and say so on the page). An automation's schedule, prompt,
autonomy level and budget are `pandora_automations` columns. Stored provider credentials, MCP
servers and per-agent tool approvals, channel accounts and workspaces are each their own table.
Each is tenant-scoped where it should be, gated by a named ability, and audited by the page that
changes it.

**3. There is no generic settings store.** `pandora_settings` stays migrated so existing
installations need no migration to drop it, and is reserved: nothing reads it, and a future use of
it needs its own decision naming the keys and why a typed column will not do.

**4. Configuration is validated where it is read.** Values are cast and checked by the code that
uses them: an unknown provider adapter, an unattributed price and a workspace disk with no
configured driver each fail with a classified exception, and an on/off switch is read with boolean
filter semantics (`ConfigFlag`) so `1`/`on`/`yes` mean on. Validation is therefore lazy — a bad
value is found by the first code path that reads it, not at deploy time. There is no separate
doctor command; `pandora:status` is the installation overview. A deploy-time validator is a
reasonable later addition and would not change this decision.

## Alternatives considered

- **Build `pandora_settings` as ADR-0010 described.** Rejected: every key it would hold already has
  a typed home with validation, tenancy and audit attached. Moving budgets out of config into it
  would also move a spend limit out of code review, which is the opposite of what a budget is for.
- **Everything in config, including agent enablement.** Rejected for the reason ADR-0010 gave and
  which still holds: an operator must be able to disable a misbehaving agent at 2am without a
  deploy. The agent's own `enabled` column is how they do it.
- **Drop the `pandora_settings` table.** Deferred: a destructive migration for an unused table buys
  nothing before v1 and costs every host a migration. It can go in a major version.

## Consequences

- The rule of thumb from ADR-0010 survives with a sharper second half: if changing it should need
  code review, it is config; if an operator should change it at 2am, it is a column on the row it
  affects, behind that row's ability.
- Changing a spend budget (`pandora.budgets`) or approval expiry needs a deploy. Per-run token and
  cost limits do not — they are on the agent.
- Per-tenant *overrides* exist only where config is keyed by tenant (`pandora.models.tenant_restrictions`,
  `pandora.tools.tenants`) or where the row itself is tenant-owned. There is no general per-tenant
  override of arbitrary keys.
- Docs that describe `pandora_settings`, a settings page or `pandora:doctor` describe nothing and
  are corrected alongside this ADR.
