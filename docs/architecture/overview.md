# Architecture Overview

> Status: written in Phase 0 as the design of record; sections 3.1, 3.2, 4, 5 and 6 revised
> 2026-12-05 to describe what shipped. Sections 1 and 2 are the original reasoning and are kept as
> such. Implementation status lives in `docs/development/progress.md`.

## 1. The forces

Six requirements shape everything, and several of them conflict:

1. **A run may take minutes** — so it cannot live in a web request, and it cannot live in PHP memory.
2. **A run may pause for a human** — approval or clarification — for an unbounded period.
3. **A run must survive worker restarts** — queue retries, deploys, crashes, provider timeouts.
4. **A run must stream** — sub-second feedback to a browser, from a queue worker.
5. **A run must be authorized continuously** — not once at the start, but at every tool call, against
   the host application's own policies.
6. **The package must install into an application that owns none of this** — no forced Redis, no
   forced vector database, no forced tenancy package, no forced routes or migrations.

Requirements 1–3 push toward durable, database-driven state. Requirement 4 pushes toward a long-lived
in-memory process. That tension is the central architectural problem, and it is what the three
candidate architectures below actually differ on.

---

## 2. Candidate architectures

### Approach A — Long-lived orchestrator process

A daemon (or a very long queue job) holds the run in memory for its full lifetime. Streaming is
direct. State is checkpointed opportunistically.

This is essentially how the reference products work, and for a single-operator daemon it is the right
answer.

| | |
|---|---|
| **For** | Simplest execution loop — a plain `while` loop. Lowest latency. Streaming is trivial. No serialisation of intermediate state. |
| **Against** | A worker restart destroys in-flight runs. An approval pause holds a worker hostage for hours. Requires process supervision Laravel apps do not universally have. Horizontally scaling means sticky routing. **Contradicts requirements 2 and 3 outright.** |

**Rejected.** Not because it is bad, but because it assumes an operator-managed daemon. Pandora must
run on a plain `queue:work`.

### Approach B — Fully event-sourced runs

Every state change is an immutable event; run state is a projection. Resumption is replay.

| | |
|---|---|
| **For** | Perfect auditability by construction. Time-travel debugging. Resumption is a solved problem. Very testable. |
| **Against** | Replay must be deterministic, but our steps include non-deterministic, non-idempotent side effects (a refund was issued; you cannot replay that). So we would need a full effect/saga layer. Projections add real query complexity across four database engines. A large conceptual tax on every host developer who has to debug it. |

**Rejected as the core model.** The audit benefit is real, but we get most of it from an append-only
step log without paying the replay tax. We adopt the *append-only* half and reject the *projection*
half — see ADR-0002.

### Approach C — Durable state machine with step-wise queued continuations ✅

A run is a database row with an explicit state. Each iteration of the execution loop is a **separate
queued job** that loads state, does one bounded piece of work, persists the result as an append-only
step, transitions the state, and dispatches the next continuation — or stops.

Pausing costs nothing: the run simply sits in `waiting_for_approval` with no job in flight.
Resumption is dispatching `ContinueAgentRun` again. A worker crash loses at most one iteration, which
the queue retries.

| | |
|---|---|
| **For** | Satisfies requirements 1, 2, 3, 5 and 6 directly. Works on any Laravel queue driver. Scales horizontally with no sticky routing. Each job is small, individually testable, and individually retryable. Pauses consume zero resources. |
| **Against** | Per-iteration load/persist overhead. State transitions must be transactional and guarded against concurrent execution. Streaming needs a solution, because the streaming provider call happens inside one job while the browser is elsewhere. |

**Selected.** The costs are engineering costs we can pay once, inside the framework. The benefits are
correctness properties we cannot retrofit.

### How Approach C solves streaming

Streaming is not in tension with Approach C once you separate the two timescales:

- The **provider HTTP stream** is consumed inside a single `ContinueAgentRun` job. That job is
  short-lived — one model turn — not the whole run.
- **Deltas are broadcast as they arrive**, coalesced on a small time/size window to avoid flooding
  Reverb with per-token events.
- The **assistant message row is persisted incrementally** (buffered writes), so a browser that
  reloads mid-stream reconstructs the partial message from the database.

The browser therefore has two independent paths to correct state: the live broadcast, and the
database. It never depends on the broadcast alone. This is the rule stated in `realtime-model.md`.

*As shipped:* the server half is built — deltas are coalesced, persisted and broadcast together,
the broadcast redacted across chunk boundaries. The packaged control center has no JavaScript build
of its own, so by default it loads no Echo client and polls the database, which is then the only
path its pages use. When broadcasting is on and the host names its own Echo bundle
(`pandora.ui.vite` or `pandora.ui.head_view`), the chat and run-detail pages take both paths: the
chat appends deltas in the browser, and polling becomes a fallback for when Echo is disconnected.
See `realtime-model.md` §6 and ADR-0011's amendment.

---

## 3. Recommended architecture

### 3.1 Shape

```
┌─────────────────────────────────────────────────────────────────┐
│ Entry points                                                     │
│  Facade / PendingAgentRun · Livewire chat · Artisan · Scheduler  │
│  Event listener · Webhook · Channel adapter · delegate tool      │
└───────────────────────────┬─────────────────────────────────────┘
                            │  creates a Run (pending) + records Trigger
                            ▼
┌─────────────────────────────────────────────────────────────────┐
│ Runs module — the state machine                                  │
│  RunFactory · RunStateMachine · RunLock · (Usage) BudgetGuard    │
└───────────────────────────┬─────────────────────────────────────┘
                            │  dispatch
                            ▼
┌─────────────────────────────────────────────────────────────────┐
│ Jobs (queue keys: agents / tools)                                │
│  StartAgentRun → ContinueAgentRun ⇄ ExecuteToolCall              │
│                → ResumeApprovedRun · ResumeRunWithUserReply      │
└───────────────────────────┬─────────────────────────────────────┘
                            ▼
┌──────────────┬──────────────┬──────────────┬────────────────────┐
│ Context      │ Providers    │ Tools        │ Approvals          │
│ providers +  │ router +     │ registry +   │ policy → pause →   │
│ memory       │ adapters     │ policy       │ resume             │
└──────────────┴──────────────┴──────────────┴────────────────────┘
                            │  every step appended
                            ▼
┌─────────────────────────────────────────────────────────────────┐
│ Persistence: runs · run_steps · messages · tool_executions ·     │
│              usage_records · audit_logs                          │
└───────────────────────────┬─────────────────────────────────────┘
                            │  redacted, versioned DTOs
                            ▼
┌─────────────────────────────────────────────────────────────────┐
│ Realtime broadcasts (optional) · control center (live or polls)  │
└─────────────────────────────────────────────────────────────────┘
```

### 3.2 Module boundaries

Modules are directories under `src/`. The rules that keep them apart are asserted by
`tests/Architecture/ModuleBoundaryTest.php` (and `NoOutboundHttpFromToolsTest.php`) with reflection
over `src/`, not left to discipline. The ones that shape the architecture:

- Only `RunStateMachine` may write `$run->state`.
- Only `ToolGatekeeper` decides a tool call, and a tool executes from exactly one place.
- No `Livewire\` or `Illuminate\Http\Request` inside `Runs`, `Providers`, `Context`, `Tools` or
  `Approvals`.
- Vendor SDK types only inside `src/Providers/Adapters/`; `Laravel\Ai` only inside its own adapter.
- Every broadcast event extends `PandoraBroadcastEvent`; every throwable extends `PandoraException`;
  everything in `Contracts\` is an interface.
- Usage is recorded from exactly one place, and a credential secret is read only where one is sent.
- No god object. There is no `PandoraManager`; the `Pandora` facade is a thin ergonomic entry point
  that delegates to module services.

The Phase 0 design also said every cross-module dependency would go through a contract in
`Contracts/`. That is not enforced and not true: modules use each other's concrete classes freely,
and `Contracts/` holds the extension points a host or package implements, not every internal seam.

| Module | Owns |
|---|---|
| `Core` | Tenancy + actor resolution, correlation IDs |
| `Agents` | Agent entity, `AgentDefinition` classes, registry, definition↔DB sync |
| `Conversations` | Conversations, sessions, participants |
| `Messages` | Message entity, roles/types, incremental streaming writes |
| `Runs` | Run entity, state machine, steps, locking, cancellation, resumption |
| `Jobs` | The queued jobs that drive a run and an automation |
| `Providers` | Provider adapters, credential resolution, normalisation, health, model catalog, router |
| `Tools` | Tool base class, registry, schema generation, validation, policy, gatekeeper, execution |
| `Skills` | Skill entity (instructions only; not composed into prompts — ADR-0008) |
| `Memory` | Memory items, scoping, retrieval, embedding + vector contracts, curation |
| `Context` | Context provider pipeline, budgeting, context files |
| `Approvals` | Approval entity, request/resolve, scopes, expiry, pause/resume integration |
| `Automation` | Automations, schedules, misfire/concurrency policy, autonomy budget, event bindings, webhooks |
| `Delegation` | Agent-to-agent calls, depth limit, ability intersection |
| `Channels` | Channel contract, inbox, identity linking, delivery |
| `Realtime` | Broadcast event DTOs, channel authorization, delta coalescing |
| `Workspaces` | File workspaces on local or object storage, path containment, quotas |
| `Mcp` | MCP client, server registry, schema hashing, approvals, the optional MCP server |
| `Extensions` | Inspection of installed Composer packages (ADR-0016) |
| `Usage` | Usage records, cost estimation, budget enforcement |
| `Audit` | Append-only audit log and the `AuditTrail` reader |
| `UI` | Livewire components, Blade views, the download controller, page authorization (`PandoraGate`, `RunAccess`) |
| `Console` | Artisan commands |
| `Support` | Redaction, config helpers, shared concerns |
| `Testing` | `FakeChannel`, `FakeMcpServer`, provider contract tests and fixtures (`FakeProvider` itself is an adapter under `Providers/Adapters/`) |

`src/Health`, `src/Models` and `src/Triggers` exist as empty directories from the Phase 0 layout.
Health probing lives in `Providers` and `Mcp`; the model catalog and router in `Providers`; triggers
in `Automation`. There is no doctor command.

### 3.3 The execution loop

`ContinueAgentRun` performs exactly one iteration:

1. Acquire the run lock (atomic cache lock + DB ownership token). Abort if held.
2. Load the run; assert the state permits continuation; assert not cancelled.
3. Check budgets — iterations, tool calls, tokens, money, wall clock. Breach → terminal state.
4. Build context (providers → budget → redaction). Append `context_retrieval` step.
5. Retrieve permitted memory. Append `memory_retrieval` step.
6. Resolve provider + model via the router. Append `model_request` step.
7. Call the provider. Stream deltas → coalesce → broadcast + buffer to the message row.
8. Append `model_response` step with normalised usage.
9. If the response is a final answer → `completed`. Append `final_response`. Broadcast. Stop.
10. If the response requests tools → for each call: validate schema, evaluate policy, check duplicate
    detection.
    - `deny` → append `tool_result` (error), continue loop.
    - `require_approval` → create `Approval`, transition to `waiting_for_approval`, broadcast, **stop
      dispatching**. The run now costs nothing until a human acts.
    - `allow` / `modify_arguments` → dispatch `ExecuteToolCall` on the `tools` queue.
11. When all tool results are in, dispatch the next `ContinueAgentRun`.
12. Release the lock. Persist usage. Broadcast the new state.

Every branch either dispatches a continuation, reaches a terminal state, or parks in a waiting state.
There is no branch that silently does nothing. That is a design rule held by review and by the
job tests in `tests/Queue/`, not by an architecture test.

### 3.4 Run states

```
pending → queued → starting → running
                                 ├→ waiting_for_tool ─┐
                                 ├→ waiting_for_approval ─┤→ running
                                 ├→ waiting_for_user ─┘
                                 ├→ paused
                                 ├→ cancelling → cancelled
                                 ├→ completed
                                 ├→ failed
                                 └→ timed_out
```

Terminal: `completed`, `failed`, `cancelled`, `timed_out`. Transitions are validated by the state
machine and performed inside a transaction with the run row locked.

---

## 4. Directory structure

```
laravel-pandora/
├── composer.json
├── config/pandora.php
├── database/migrations/
├── resources/views/          # layouts/ components/ livewire/ errors/ — namespaced pandora::
├── routes/
│   ├── web.php  webhooks.php  channels.php
├── src/
│   ├── PandoraServiceProvider.php   Pandora.php
│   ├── Facades/Pandora.php
│   ├── Contracts/            # extension points a host or package implements
│   ├── Core/                 # tenancy, actor, correlation
│   ├── Agents/  Conversations/  Messages/  Runs/  Jobs/
│   ├── Providers/  Tools/  Skills/  Delegation/
│   ├── Memory/  Context/  Approvals/
│   ├── Automation/  Channels/  Extensions/
│   ├── Realtime/  Workspaces/  Mcp/
│   ├── Usage/  Audit/
│   ├── UI/                   # Livewire components, Http/ controllers, page authorization
│   ├── Console/Commands/
│   ├── Exceptions/
│   ├── Support/              # redaction, config helpers, shared concerns
│   └── Testing/              # FakeChannel, FakeMcpServer, provider contract tests
├── tests/                    # Pest, one directory per module plus Architecture/ Security/
│                             # Performance/ Database/ Queue/ Feature/ Unit/
└── docs/
```

Each module directory follows the same internal shape where applicable:

```
Runs/
├── Run.php                  # Eloquent model
├── RunStep.php
├── Enums/RunState.php  Enums/RunStepType.php
├── RunStateMachine.php
├── RunFactory.php
├── RunLock.php
└── RunCanceller.php
```

---

## 5. Control-center page map

Fourteen pages as shipped (the Phase 0 design listed nineteen groups). Each is authorized
independently (`security-model.md` §5).

| Page | What it holds |
|---|---|
| Dashboard | recent runs, system status |
| Chat | conversation list, thread (newest 50 messages, load earlier), composer, tool cards, approval cards |
| Agents | index; detail tabs: Overview · Instructions · Models · Limits & Autonomy · Automations · Runs · Usage · Skills (read-only list) · Memory · Workspace · Permissions · Channels |
| Runs | list by state; run detail with the trace paginated at 50 steps; raw trace and errors for `runs.trace.view` |
| Tools | registry: name, group, risk, approval requirement, version, description, schema |
| Providers | credential status, models, capabilities, health, pricing |
| Automations | list with next/last run, editor (overview · schedule · behaviour · history · webhook), occurrence history including refusals, manual run, webhook secret rotation, the agent-proposal queue |
| Approvals | pending and resolved approvals |
| Memory | search, scope, type, sensitivity, suggested memories awaiting review |
| Workspaces | listing, containment-checked browsing, quota and recount, streamed download |
| Channels | installed adapters, accounts, identities and whether each is linked, recent deliveries. It can unlink and cannot link (ADR-0015); a separate page redeems a link code |
| Extensions | what Composer installed, what each package declares and registered, and the difference. Read-only by construction (ADR-0016) |
| MCP | servers, transport, health, discovered tools, per-agent approval by schema hash |
| Usage | per-model tokens, requests and cost aggregated over a selected period; recent calls |

Not built, though Phase 0 planned them: a Conversations page, a Skills page (no import, editor or
validation — ADR-0008), a Logs & Audit page (the audit log is readable through the `AuditTrail`
contract, gated by `pandora.audit.view`), a Health page (`pandora:status` covers part of it) and a
Settings page (ADR-0018).

## 6. Installation modes

**Full control-center mode** — the default. `pandora.routes.enabled` and `pandora.ui.enabled` both
default to true, so installing the package (with Livewire present) registers the control center's
routes under `pandora.routes.prefix`, behind `pandora.routes.middleware` (`web`, `auth`).

**Headless mode** — set `pandora.ui.enabled = false`. The service provider, contracts, migrations,
jobs and facade work as before; no control-center routes or Livewire components are registered.
Setting `pandora.routes.enabled = false` also withdraws the automation webhook route. Broadcast
channel authorization is registered whenever `pandora.realtime.enabled` is on, and the MCP server
route only when `pandora.mcp.server.enabled` is on (off by default). There is no HTTP API.

Migrations are not loaded from the package: `pandora:install` (or `vendor:publish --tag=pandora-migrations`)
publishes them into the host, which runs them.

## 7. Related documents

- `security-model.md` — trust boundaries, threat model, authorization
- `execution-model.md` — state machine, jobs, locking, budgets, resumption
- `provider-model.md` — provider contracts, normalisation, routing, failover
- `database-model.md` — schema, keys, indexes, portability
- `realtime-model.md` — broadcast DTOs, channels, delta coalescing, reconnection
- `../adr/` — the decisions and their alternatives
