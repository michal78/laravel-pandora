# Delegation

Delegation is one agent handing a self-contained piece of work to another and
waiting for the answer. It is an ordinary built-in tool, `delegate_to_agent`,
not a privileged path into run creation (ADR-0007). An agent that may not
delegate is simply not given the tool.

## Turning it on

Two things are needed, and neither is granted by default.

1. The calling agent must be allowed the tool, like any other tool.
2. The calling agent must name the agents it may delegate to. That allowlist is
   stored on the agent row as `delegation_policy.allow` and is empty by default.

```php
final class TriageAgent implements AgentDefinition
{
    public function define(AgentBlueprint $agent): AgentBlueprint
    {
        return $agent
            ->name('Triage')
            ->instructions('Work out what the customer needs. Hand billing questions to the billing agent.')
            ->tools(['delegate_to_agent', 'lookup_order'])
            ->delegatesTo(['billing']);
    }
}
```

The allowlist is set in the class (`delegatesTo()`) or on the row. The agent
page's Permissions tab shows it and cannot edit it.

Naming an agent decides who may be **asked**. It never decides what the answer
is allowed to do. That is the intersection below.

## What the model sends

```json
{ "agent": "billing", "instruction": "Order 1234 was charged twice on 3 May. Confirm whether a refund is due and say how much." }
```

`agent` is a slug. `instruction` is 3 to 8,000 characters and must be
self-contained: the child does not see the parent's conversation.

`delegate_to_agent` is `medium` risk. In an unattended run at `observe_only` or
`suggest` the autonomy clamp refuses it, as it refuses any non-low-risk tool.
Its `authorize()` accepts any actor, user or system, and refuses only a run
with no actor at all.

## The checks, in order

`DelegationGuard` decides whether the child may exist at all. The first check
that fails is the reason recorded.

| Check | Refusal | Audit action |
|---|---|---|
| The target agent exists | `agent_unavailable` | `delegation.denied` |
| It is enabled | `agent_unavailable` | `delegation.denied` |
| It belongs to the parent run's tenant (a cross-tenant target is reported as not existing) | `agent_unavailable` | `delegation.denied` |
| It is in the caller's `delegation_policy.allow` | `not_allowed` | `delegation.denied` |
| The child's depth would not exceed `delegation.max_depth` | `depth_exceeded` | `delegation.depth_exceeded` |
| The target is not the caller itself or any ancestor in this run tree | `cycle_refused` | `delegation.cycle_refused` |

Every refusal is a **tool error**, not a run failure. The parent receives a
sentence it can act on, keeps running, and the refusal is recorded as a
`delegation` step on its trace and as a `warning` audit entry.

## The intersection

A child run may use only the tools that **both** the parent run and the child
agent could use. Never the union, and never the child agent's list on its own.

`AbilityIntersection` computes this once, at delegation time, and freezes it
on the child run as `effective_tools`. Each side is the agent's allowlist plus
`tools.always_available`, minus its denylist, resolved against the registry.
If the parent is itself a child, its frozen list is used, so abilities can only
shrink as a tree deepens. Widening an agent's allowlist afterwards does not
widen a delegation already made.

The tools the child agent is configured with but did not receive are recorded
as `withheld_tools` on the trace step and the `delegation.started` audit entry,
on allowed delegations too. That answers "why could the delegate not do X?"
without re-deriving it from two allowlists weeks later.

The gatekeeper enforces the intersection at layer 2, for registry and remote MCP
tools alike. The intersection carries the remote tools that both the parent's
agent and the child's hold a live approval for, so an MCP tool approved only for
the child agent is refused to a delegated child. See [MCP](mcp.md).

## Who the child acts for

The **actor passes down unchanged**. A child started by a run acting for a user
acts for that same user, and every tool it calls is authorized against that
user. An agent is never an actor. A run acting for a system actor delegates as
that system actor.

The child also inherits the parent's session, tenant and correlation id. It
does **not** get the parent's conversation: its messages are its own working
notes, and the parent sees only the result. A conversation-less run rebuilds
its own tool loop from its tool executions (`RunToolLoopProvider`; see
[context](context.md)).

A child run inherits the parent's `autonomy_level`, narrowed by the child
agent's own when that is stricter, and it is written when the child is created,
before any job runs. Under an `act_with_approval` parent the child pauses for
approval on every mutating tool, and under `observe_only` or `suggest` it is
refused them. The child of an interactive parent is interactive. High and
critical tools pause under the approval floor in every case.

## Limits on the tree

```php
// config/pandora.php
'delegation' => [
    'max_depth' => env('PANDORA_MAX_DELEGATION_DEPTH', 2),
    'max_result_length' => 8000,
],
```

- **`max_depth`**: a root run is depth 0, so the default allows a parent, a
  child and a grandchild. Cast to an integer, so a string from the environment
  works.
- **Cycles** are refused outright rather than left for the depth limit to end.
  `A → B → A` would otherwise spend the tree's budget getting there.
- **Budget**: a run's token and cost budget covers the whole tree. A child's
  usage is debited from the same total, and the limit comes from the agent at
  the **root** of the tree, not from the child agent's own row. A delegate with
  a generous budget cannot raise the ceiling on work started under a tighter
  one.
- **`max_result_length`**: the child's answer is redacted and cut to this many
  characters before the parent's model reads it, with a note saying it was
  truncated. It arrives as a tool result,
  which is where every untrusted string in Pandora enters a prompt.

## How the parent gets its answer

The parent's tool call stays `running` while the child works, and the parent
run waits without holding a worker. When the child reaches a terminal state,
`DelegationCompleter` closes the call and resumes the parent:

| Child ends | The parent's tool result |
|---|---|
| `completed` | success, with the child's output (redacted, bounded) |
| `cancelled` | failure: the delegate was cancelled |
| `timed_out` with `BudgetExceeded` | failure: the shared budget is exhausted, and delegating again will not help (`budget_exhausted: true`) |
| `timed_out` otherwise | failure: the delegate ran out of time |
| `failed` | failure with the child's error message, bounded |

The result data carries `child_run_id`, the terminal `state` and the
`delegation_depth`. On the run page a parent links to its children (the first
25, with a count when there are more), and a child links to its parent.

## Audit

| Action | When |
|---|---|
| `delegation.started` | A child run was created. Metadata: target agent, `effective_tools`, `withheld_tools`, parent run and agent, depth. |
| `delegation.denied` | Target missing, disabled, in another tenant, or not allowlisted. |
| `delegation.depth_exceeded` | The tree is at `max_depth`. |
| `delegation.cycle_refused` | The target is already running higher up the chain. |
| `delegation.completed` | The child reached a terminal state. Metadata: its state, tokens and cost. |
| `tool.delegated` | On the parent's `delegate_to_agent` call, when it is handed to the child. The call is still open. |
| `tool.executed` / `tool.failed` | On the same call, when the child ends: `executed` if it completed, `failed` otherwise. Metadata includes `delegated: true` and `child_run_id`. |

## Related

- [Tools](tools.md): the layers every tool call clears, including the child's
- [Agents](agents.md): `delegatesTo()` and the Permissions tab
- `docs/architecture/security-model.md`, T7 (budgets) and T8 (delegation)
