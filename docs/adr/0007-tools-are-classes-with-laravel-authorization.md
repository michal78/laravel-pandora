# ADR-0007: Tools are PHP classes authorized against the actor, not the agent

- **Status:** accepted
- **Date:** 2026-08-05

## Context
A tool is where an agent touches the application, and therefore where every safety property is won or
lost. The framework must make the safe thing the easy thing for a Laravel developer.

## Decision
A tool is a class extending `Tool` with a typed input DTO, Laravel validation rules (from which the
JSON schema is generated), a declared risk level, and an `authorize()` method checked against the
**acting user's** Laravel gates and policies — not the agent's. A tool call must clear five layers:
registry → agent allow/deny → tenant restriction → `ToolPolicy` → `Tool::authorize()`.

## Alternatives considered
- **Closure-based tools.** Fast to write, but not discoverable, not testable in isolation, and give
  nowhere natural to declare risk or authorization. Rejected.
- **Attribute-only definition.** Elegant for metadata but cannot express real authorization logic.
  Adopted *additionally* for metadata, not as the whole mechanism.
- **Schema hand-written as an array.** Rejected as the primary path: it duplicates validation rules
  and the two drift. Generation from rules keeps one source of truth. A raw schema override remains
  available for exotic cases.

## Consequences
- An agent can never do something the acting user could not do themselves. This is the single most
  important safety property in the system.
- Host developers write ordinary Laravel authorization and get agent safety as a side effect.
- Schema generation must cover the rule set it claims to; unsupported rules fail loudly at
  registration rather than producing a wrong schema.

## Amendment — 2026-12-05 (v1 readiness): the layers as shipped

The decision — tools are classes, authorized against the actor — stands. "Five layers" undercounts
what `ToolGatekeeper::evaluate()` does, and the order matters to anyone writing a `ToolPolicy`, so
the shipped sequence is recorded here. Every decision names the layer that settled it
(`AuthorizationLayer`) on the run trace.

1. **Registry.** Resolution is split by origin before any lookup: a name containing the MCP
   namespace separator (`Namespacing::separator()`, `-` by default) goes only to
   `RemoteToolResolver`, any other name only to the core `ToolRegistry`. An unapproved or unknown
   remote tool is refused here, exactly as an unknown core tool is.
2. **Agent.** The agent's denylist, then — for a delegated run — the frozen ability intersection
   (`effective_tools`), then the allowlist or `pandora.tools.always_available`. For a remote tool
   its per-agent, per-hash approval *is* its allowlist entry (ADR-0014), so the approval replaces
   the allowlist check and nothing else: the denylist and the delegation intersection apply to it as
   they do to a core tool. The intersection carries the remote tools both parent and child agents
   are approved for. Until the v1.0 readiness audit a remote tool skipped this layer entirely, so a
   delegated child could call a remote tool its parent had no approval for;
   `Security/RemoteToolNarrowingTest` now fails if it does.
3. **Tenant.** `pandora.tools.tenants`.
4. **Autonomy** (unnumbered in the code). For a run nobody is watching, the agent's or
   automation's autonomy level can refuse a mutating tool outright (ADR-0009). It sits here rather
   than in `ToolPolicy` so a host that rebinds the policy cannot lose it.
5. **Validation.** The model's arguments against the tool's rules, so the policy reasons about
   clean values. Re-run after a policy rewrites arguments.
6. **Policy.** `ToolPolicy`: allow, deny, require approval or confirmation, or modify arguments.
7. **Tool.** `Tool::authorize()` against the acting user — the property this ADR is about.
8. **Approval floor.** Only after all of the above: an `act_with_approval` run pauses on anything
   mutating, whatever the policy said; otherwise a tool whose risk is in
   `pandora.approvals.required_for` pauses unless the policy returned an explicit
   allow-without-approval.

Since 2026-12-05 the Pandora MCP server decides every `tools/call` through the same
`ToolGatekeeper` (ADR-0014's amendment), so this sequence is the only path by which any tool runs.
