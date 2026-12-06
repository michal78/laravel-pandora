# Control-center access

Pandora ships no authentication. The control center sits behind
`routes.middleware` (`['web', 'auth']` by default) and the guard named in
`auth.guard` (`PANDORA_GUARD`, null for the application default). Behind that,
every page and action checks a Laravel gate.

## Abilities and their defaults

Each ability in `pandora.abilities` is a gate named `pandora.<key>`. At boot,
Pandora defines every gate your application has not defined itself:

- `pandora.access`, `pandora.chat` and `pandora.usage.view` allow any
  authenticated user;
- **every other ability is denied.**

A gate you define with the same name is never overridden. Define it in a
service provider:

```php
Gate::define('pandora.access', fn (User $user) => $user->hasTeamAccess());
Gate::define('pandora.runs.trace.view', fn (User $user) => $user->isOperator());
```

`usage.view` is allowed because token counts are not administrative and cannot
cause harm. `costs.view` stays denied because what they cost is commercially
sensitive.

| Ability | Default | Grants |
|---|---|---|
| `pandora.access` | allowed | Opening the control center at all |
| `pandora.chat` | allowed | The chat page, and sending messages |
| `pandora.usage.view` | allowed | The usage page (tokens) |
| `pandora.costs.view` | denied | Cost figures on the usage page and the agent Usage tab |
| `pandora.prompts.view` | denied | Reading **and** writing agent instructions and automation prompts |
| `pandora.tools.io.view` | denied | Tool arguments and results on chat, approval and run pages, including the before and after values of arguments a policy rewrote (without it, only the changed field names show); tool schemas on the tools page |
| `pandora.runs.trace.view` | denied | Every run, raw provider metadata, step error details, and cancelling other people's runs |
| `pandora.approvals.resolve` | denied | Approving and denying tool calls |
| `pandora.agents.manage` | denied | Creating, editing and deleting agents; attaching a workspace |
| `pandora.automations.manage` | denied | Creating, editing, enabling and running automations |
| `pandora.memory.manage` | denied | The memory page |
| `pandora.workspaces.access` | denied | The workspaces page, its actions, and file downloads |
| `pandora.mcp.manage` | denied | The MCP page, and approving remote tools there |
| `pandora.providers.manage` | denied | The deployment details on the providers page: stored credentials, catalog maintenance, stale pricing |
| `pandora.channels.view` | denied | The channels page |
| `pandora.channels.manage` | denied | Creating and editing channel accounts; binding them to agents |
| `pandora.extensions.view` | denied | The extensions page |
| `pandora.audit.view` | denied | Reading the audit log through the `AuditTrail` contract. There is no audit page. |
| `pandora.settings.manage` | denied | Subscribing to the `pandora.system` broadcast channel. No page uses it. |
| `pandora.tools.manage` | denied | Nothing. It is defined, and no code in `src/` checks it. |

`pandora:install` lists the same three default grants.

## Pages

Every page below needs `pandora.access` unless the row says otherwise.

| Page | To open it | Inside it |
|---|---|---|
| `/pandora` (dashboard) | `access` | |
| `/pandora/chat` | `access` + `chat` | Only your own conversations are listed. Opening one needs you to be its creator or a participant. Approval buttons need `approvals.resolve`, except Confirm and Decline on a confirmation you asked for yourself; tool I/O needs `tools.io.view`. See [per-agent chat](#per-agent-chat). |
| `/pandora/agents`, `/pandora/agents/{agent}` | `access` | Editing needs `agents.manage`. Instructions need `prompts.view`, and editing them needs both. Costs need `costs.view`. Binding channels needs `channels.manage`. See [agents](agents.md). |
| `/pandora/automations`, `/pandora/automations/{automation}` | `access` | Changes need `automations.manage`. The prompt needs `prompts.view`. Without it the prompt is not sent to the browser, and saving leaves it untouched. |
| `/pandora/runs` | `access` | Lists runs in the tenant. Cancel follows the [run rule](#runs). |
| `/pandora/runs/{run}` | `access` + the [run rule](#runs) | Raw provider metadata and step error details need `runs.trace.view`. Tool arguments and results need `tools.io.view`. |
| `/pandora/tools` | `access` | Schemas need `tools.io.view`. |
| `/pandora/approvals` | `access` | Lists approvals. Deciding needs `approvals.resolve`; arguments need `tools.io.view`. |
| `/pandora/memory` | `access` + `memory.manage` | |
| `/pandora/mcp` | `access` + `mcp.manage`, checked on mount and on every render | Approving sends the schema hash the page showed, and is refused if the tool changed since. |
| `/pandora/channels` | `channels.view` (404 when `features.channels` is off) | Changes need `channels.manage`. |
| `/pandora/channels/link` | `access` (404 when `features.channels` is off) | Where a person redeems a link code for their own identity. |
| `/pandora/extensions` | `extensions.view` (404 when `features.extensions` is off) | |
| `/pandora/workspaces` and `/pandora/workspaces/{workspace}/download` | `access` + `workspaces.access`, on mount and on every render (404 when `features.workspaces` is off) | |
| `/pandora/providers` | `access` | Deployment details need `providers.manage`. |
| `/pandora/usage` | `usage.view` | Costs need `costs.view`. |

A page that refuses answers 403. A feature that is switched off answers 404 for
everybody, whatever abilities they hold.

The Livewire components hold back what a person may not see, not just the
view. Instructions, prompts and `raw_meta` are not loaded into the component,
so they are absent from the snapshot sent to the browser.

## Runs

`Pandora\UI\RunAccess` decides who may open a run page and who may cancel a run.

**Viewing.** The first rule that matches allows:

1. You hold `pandora.runs.trace.view`. You see every run in the tenant.
2. You are the run's actor, the person the agent acted for.
3. The run is a delegated child. It answers to the run at the top of its tree:
   you see it exactly when you may see that run. Children are created with no
   conversation, so without this rule a child of a private conversation's run
   would fall under the next one. A child whose parent chain is broken is
   refused.
4. The run has no conversation (an automation, an API call, a webhook). Any
   `access` holder may see it, as the runs list shows it.
5. The run belongs to a conversation, and you are that conversation's creator
   or a participant. This is the same rule the chat page applies.

Anyone else gets 403. `runId` is locked on the component, so it cannot be
swapped from the browser.

**Cancelling** is narrower: the run's own actor, or `pandora.runs.trace.view`.
Seeing that a run exists is not authority to stop somebody else's work. The
Cancel button is hidden for everyone else, and the action refuses them on the
runs list and the run page alike.

## Per-agent chat

`pandora.chat.agent.{slug}` (for example `pandora.chat.agent.support`) narrows
who may chat with one agent.

- **Not defined** (the default): no per-agent restriction. Anyone with `chat`
  may chat with every enabled agent.
- **Defined by your application**: it decides. An agent whose gate refuses the
  user is left out of the agent picker. A forged agent slug in the request
  cannot reach it, and sending into an existing conversation checks the agent
  that conversation is bound to.

Pandora does not register these gates, because the abilities config cannot
list one key per agent. Define them only for agents you want to restrict.

```php
Gate::define('pandora.chat.agent.finance', fn (User $user) => $user->inFinanceTeam());
```

## Broadcast channels

When `realtime.enabled` is on, Pandora registers private channels and
authorizes each subscription on the server. The id in a channel name is an
input, never a claim. The names below use the default prefix; `pandora.` is
`realtime.channel_prefix`.

| Channel | Who may subscribe |
|---|---|
| `pandora.conversation.{id}` | `access`, same tenant, and the conversation's creator or a participant |
| `pandora.run.{id}` | `access`, same tenant, and the run's actor, or someone allowed its conversation, or `runs.trace.view` |
| `pandora.user.{id}` | that user |
| `pandora.tenant.{id}` | `access`, and the subscriber's current tenant is that tenant |
| `pandora.approvals.{userId}` | that user, with `approvals.resolve` |
| `pandora.system` | `settings.manage` |

The run channel is stricter than the run page for runs with no conversation.
The page allows any `access` holder; the channel needs the actor or
`runs.trace.view`. The packaged pages subscribe only when live updates are on
(an Echo client named in `ui.vite` or `ui.head_view`, and broadcasting on). The
chat subscribes to the conversation channel and run detail to the run channel,
and each subscription goes through the same authorization. Without live updates
they load no Echo client and subscribe to nothing; see
[installation](installation.md#realtime-optional).

## Console commands

Artisan commands do not go through these gates. Anyone who can run
`php artisan` on the server has the authority of the deployment. Two
exceptions: `pandora:memory:export` and `pandora:memory:forget` check
`memory.manage` and need a gate that allows it with no signed-in user; see
[memory](memory.md).

## Tenancy and abilities

Abilities are per user. They are not per tenant. Tenant isolation comes from
the tenant scope on every query, not from these gates, so a user with
`runs.trace.view` sees every run **in their current tenant**. See
[tenancy](tenancy.md).
