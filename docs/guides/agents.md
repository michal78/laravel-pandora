# Agents

An agent is a configured identity — instructions, a model preference, limits,
budgets, an autonomy level and a tool policy. It is a definition, never a
running process. Starting one produces a `Run`.

## Two ways to define one, on purpose

|  | Class-defined | Database-defined |
|---|---|---|
| Lives in | your application's version control | the `pandora_agents` table |
| Created by | a class implementing `AgentDefinition` | the control center, or a seeder |
| Reviewed by | code review | whoever holds `pandora.agents.manage` |
| Changed by | editing the class and deploying | editing it in the control center |
| Best for | agents your application depends on | agents your operators tune |

Both are the same row in the same table. The difference is who is allowed to
decide what, and that difference is enforced rather than documented.

## Class definitions win, field by field

```php
final class SupportAgent implements AgentDefinition
{
    public function define(AgentBlueprint $agent): AgentBlueprint
    {
        return $agent
            ->name('Support')
            ->instructions('Help customers resolve support issues.')
            ->model('anthropic', 'claude-sonnet-4-5')
            ->tools(['group:read-only']);
    }
}
```

Register it under `agents.definitions` in `config/pandora.php`, or call
`Pandora::define(SupportAgent::class)` from a service provider. Definitions sync
**lazily**. Booting issues no query. A definition is written to the database
the first time an agent is looked up in a tenant, for example by
`Pandora::agent('support')`, `pandora:agent:list` or the agents page. The
registry is keyed by tenant, so in a multi-tenant deployment each tenant gets
its own row. From then on:

- **The fields it sets are authoritative.** Name, instructions, model and tool
  policy above are owned by the class. The control center shows them and
  states which class decides them. Attempting to change one there is refused,
  with nothing saved — including the rest of that submission.
- **The fields it leaves unset stay yours.** This definition sets no autonomy
  level, no budgets and no limits, so an operator can raise the token budget or
  drop autonomy to `observe_only` without touching the class, and the next
  deploy will not revert it.

That split is the whole design. A control-center edit that the next deploy
would silently undo is worse than one that is refused, because nothing in the
logs explains it six months later.

To take a field back from operators, set it in the class. To hand one over,
stop setting it.

### What a definition can set

| Method | Field | Notes |
|---|---|---|
| `name()`, `description()` | `name`, `description` | Name defaults to the headline of the slug. |
| `instructions()` | `role_instructions` | The persona. The framework preamble is added by the context pipeline and is not settable; see [context](context.md). |
| `model($provider, $model)` | `default_provider`, `default_model` | Unset means `pandora.providers.default` / `pandora.models.default`. |
| `fallback([...])` | `fallback_models` | Tried in order on a failover-eligible error. Each entry is `provider/model`, `provider:model` or a bare model on the agent's provider. See [providers](providers.md). |
| `options([...])` | `provider_options` | Passed to the provider adapter. |
| `tools([...])` | `tool_policy.allow` | Names, `name@version`, aliases or `group:name`. An empty allowlist means **no** tools. |
| `denyTools([...])` | `tool_policy.deny` | Denial wins over the allowlist, so a group can be granted with one member carved out. |
| `delegatesTo([...])` | `delegation_policy.allow` | Agents this one may hand work to, by slug. See [delegation](delegation.md). |
| `maxIterations()`, `maxToolCalls()`, `timeout()` | `max_iterations`, `max_tool_calls`, `max_duration_seconds` | Run limits. |
| `contextBudget($tokens)` | `context_budget_tokens` | The token budget for assembled context. It must cover the framework preamble plus the instructions, or every run fails; see [context](context.md). |
| `autonomy(AutonomyLevel::...)` | `autonomy_level` | The ceiling for unattended runs. See ADR-0009. |
| `enabled()` | `enabled` | |
| `metadata([...])` | `metadata` | Free-form. `metadata.context_files` lists files the context pipeline attaches; see [context](context.md). |

Token and cost budgets (`token_budget`, `cost_budget_minor`, `currency`) have no
blueprint method. They are set in the control center or on the row.

When a class definition first creates its row, a field the class does not set
takes its value from `agents.defaults` in `config/pandora.php`:

```php
'defaults' => [
    'max_iterations' => 12,
    'max_tool_calls' => 30,
    'max_duration_seconds' => 600,
    'context_budget_tokens' => 24000,
    'autonomy_level' => 'suggest',
],
```

### Renaming and removing

The slug identifies a definition. It comes from a **static** `slug()` method if
the class defines one, otherwise from the class name with a trailing `Agent`
removed, in kebab case (`SupportAgent` → `support`, `TinyBudgetAgent` →
`tiny-budget`). A non-static `slug()` fails when the agent is looked up. Changing it
creates a second agent rather than renaming the first.

Deleting the class does not delete the row — history, runs and conversations
are preserved. The agent becomes fully editable in the control center, and the
page says so. Reinstalling the class takes its fields back.

## The control center

`/pandora/agents` lists every agent with its source, model, autonomy level,
status and run count. Opening one gives these tabs:

| Tab | What it holds | Editable |
|---|---|---|
| Overview | name, description, enabled, identifier | with `agents.manage` |
| Instructions | system instructions and role instructions (the persona) | with `agents.manage` **and** `prompts.view` |
| Models | provider, model, and the ordered fallback chain, one `provider:model` per line | with `agents.manage` |
| Limits & Autonomy | iterations, tool calls, timeout, context budget, token and cost budgets, autonomy level | with `agents.manage` |
| Automations | automations that run this agent | no |
| Skills | attached skills and whether the agent can call the tools each one says it needs | no |
| Memory | the newest 50 **agent-scoped** memory items, any status | no |
| Workspace | the workspace this agent may use | attach/detach with `agents.manage` |
| Channels | channel accounts bound to this agent | bind/unbind with `channels.manage` |
| Permissions | the agents it may delegate to, and the remote MCP tools approved for it | no |
| Runs | this agent's recent runs, linked to their traces | no |
| Usage | calls and tokens for this agent; cost with `costs.view` | no |

The system instructions field is stored separately from the persona and sent
with it. It is not the framework preamble, which is fixed in code and added to
every request (see [context](context.md)).

**Tools** is shown as a pending tab with a note and no phase number. Tool grants
are stored and enforced today, but they are edited in a class definition or on
the row, not on this page. **Workspace** and **Channels** become pending tabs
when their feature flags (`features.workspaces`, `features.channels`) are off.
Delegation allowlists are likewise set in the class (`delegatesTo()`) or on the
row. The Permissions tab only shows them.

Creating an agent here produces a database-defined one. It starts **disabled**,
at **`observe_only`**, with **no tools** — you enable it once you have told it
what to do, rather than the other way round.

## Skills

A skill is a named, versioned body of instructions stored in `pandora_skills`
(ADR-0008). It is instructions and never code: there is no column that could
hold something executable, and no loader that would run one.

What ships is narrow, and this section says exactly how narrow:

- A skill is created by your own code or a seeder (`Skill::create([...])`).
  There is no control-center form, no command and no manifest installer. MCP
  skill discovery exists as a class with no caller (see [MCP](mcp.md)).
- It is attached with `$agent->attachSkill($skill)`, not Eloquent's `attach()`.
  The pivot has a ULID key that `attach()` would not fill.
- The Skills tab lists attached skills and, for each `required_tools` entry,
  whether the agent can actually call it. The check uses the gatekeeper's
  reference rules: `group:` grants, aliases, `name@version`, deny entries, and
  an unregistered tool counting as unmet. It does not check tenant rules or a
  delegated intersection.
- `required_tools` and `required_abilities` are declarations. They grant
  nothing. A skill whose requirements are unmet is shown as such.
- **No skill's instructions reach a model.** No context provider reads
  attached skills, so attaching one changes the Skills tab and nothing a run
  does. Until the pipeline includes them, put instructions an agent must follow
  in its own instructions or in a context file ([context](context.md)).

## Abilities

| Ability | Grants | Default |
|---|---|---|
| `pandora.access` | seeing the roster and every tab except Instructions | authenticated users |
| `pandora.agents.manage` | creating, editing and deleting; attaching a workspace | **denied** |
| `pandora.prompts.view` | reading *and* writing instructions | **denied** |
| `pandora.costs.view` | the cost figure on the Usage tab | **denied** |
| `pandora.channels.manage` | binding channel accounts on the Channels tab | **denied** |
| `pandora.memory.manage` | the link from the Memory tab to the Memory page | **denied** |

Without `prompts.view`, instructions are not sent to the browser at all. They are
not in the page's Livewire snapshot, only hidden in the view.

`agents.manage` is administrative because an agent row decides which tools a
language model can reach. `prompts.view` gates instructions in both directions:
you cannot safely edit what you are not allowed to read.

Define any of these as an ordinary Laravel gate and Pandora's default steps
aside — the package never overrides an application's authorization decision.

## Audit

Every change is recorded. `agent.updated` carries the tab, the attributes that
changed, and both before and after values, so "who raised autonomy, and from
what" has an answer. `agent.deleted` is recorded at `warning` severity, and the
delete is soft — runs, conversations and audit history are untouched.

## From the console

```bash
php artisan pandora:agent:list          # every agent, with its source
php artisan pandora:agent:run support "Summarise ticket 4181"
```

`pandora:agent:run {agent} {prompt} [--trace] [--queue]` runs as the system
actor `console`, synchronously unless `--queue` is given. A system actor has no
user, so tools whose `authorize()` needs one refuse it. It exits `0` for a
completed run (or a queued one), `1` for a failed, cancelled or timed-out one,
and `3` when the run is waiting for approval or for the user, or is paused. The [quick start](quick-start.md) quotes the output of both commands.

## Related

- [Tools](tools.md) — what an agent may do, and the five authorization layers
- [Providers](providers.md) — models, routing, fallback and cost
- [Context](context.md) — what is sent to the model, and the budget
- [Delegation](delegation.md) — one agent handing work to another
- ADR-0009 — bounded autonomy, and what each level permits
