# Security Model

> Status: v0.1.4, revised 2026-12-05 for the v1-readiness changes (run access, MCP server
> gatekeeping, synchronous automation autonomy, link-code redemption, preamble budget, page gates).
> Every T1–T15 control below has been removed one at a time and the resulting failure recorded
> (Phase 9 criterion 17, closed 2026-08-25); the evidence and every finding are in
> `docs/development/phase-9-acceptance.md`. Controls added after that audit name their own tests.
> Where a row says a control is absent, latent or wired to nothing, that is the current state, not a
> plan.

## 1. Statement of position

OpenClaw's security documentation is admirably direct: it "is not a hostile multi-tenant security
boundary for multiple adversarial users sharing one agent or gateway," and for adversarial scenarios
recommends deploying separate gateways under distinct OS users. That is the correct engineering
answer *for a personal agent daemon*.

Pandora cannot make that statement, because Pandora is installed into applications that serve
mutually-untrusting users. **Everything in this document exists because we chose the harder trust
model.**

We are equally direct about a limit: **prompt injection is not solved, and Pandora does not claim to
solve it.** The model will at some point be persuaded to try something it should not. Pandora's design
assumes that will happen and constrains what a persuaded model can reach.

## 2. Trust boundaries

```
┌──────────────────────────────────────────────────────────────┐
│ TRUSTED — deployment-controlled, version-controlled          │
│   config/pandora.php · AgentDefinition classes · Tool classes│
│   Laravel policies · migrations · framework system prompt    │
└──────────────────────────────────────────────────────────────┘
      ▲ only a deploy changes this
┌──────────────────────────────────────────────────────────────┐
│ SEMI-TRUSTED — admin-authored at runtime, audited            │
│   DB agent config · tool policies · automations · MCP servers│
│   provider credentials · workspace roots                     │
└──────────────────────────────────────────────────────────────┘
      ▲ requires an authorized admin + an audit record
┌──────────────────────────────────────────────────────────────┐
│ UNTRUSTED — assume hostile, always                           │
│   user messages · model output · tool output · retrieved docs│
│   memory contents · imported skills · MCP tool descriptions  │
│   channel messages · uploads · context files · HTTP responses│
└──────────────────────────────────────────────────────────────┘
```

**The load-bearing rule: model output is untrusted input.** A tool call is a *request*, never an
instruction. It is validated, policy-checked and authorized exactly as if it had arrived as an
unauthenticated HTTP request from the internet — because in effect it did.

## 3. Threat model

| # | Threat | Control |
|---|---|---|
| T1 | Injected instructions in a document/webpage/tool result cause a destructive tool call | Tool calls are authorized against the *actor's* abilities, not the agent's. Tools at the risk levels in `pandora.approvals.required_for` (`high`/`critical` by default) require approval. Untrusted content is delimited with a marker it **cannot write** — `UntrustedBlock` neutralises the closing tag — labelled, and kept out of the system position. The approval card shows the arguments that will execute, plus a labelled diff of anything a policy changed. Verified end to end by `Security/InjectionToDestructiveCallTest`: a model reads a poisoned document, demands a refund, and is parked for a human. Also `UntrustedContextTest`, `ApprovalArgumentFidelityTest`, `ApprovalFloorAgreementTest`. |
| T2 | Cross-tenant data leak | Tenant column on every data-bearing table (except the deployment-wide model catalog and provider health, which hold no tenant data) + global scope + `TenantResolver`. The agent registry's in-process cache is keyed by tenant, so a long-lived worker cannot hand one tenant's agent to another (`Security/AgentRegistryTenancyTest`). Direct-ID lookups are always tenant-scoped. Optional **strict tenancy** makes a missing tenant fail closed instead of unscoped (§7). Explicit tests, including `Security/StrictTenancyTest`. |
| T3 | Cross-session context leak (two users, one conversation; shared channel inbox) | Session is a security boundary keyed on `(tenant, agent, actor, channel, participant, origin)`. Context and memory retrieval are session-scoped. **Channel identity is never application identity**: an unlinked participant gets no actor, no session and no run, and nothing infers a host user from a channel-supplied email, username or id (ADR-0015). Linking needs a code issued into the channel *and* redemption in an authenticated host session; a re-link bumps an epoch inside the isolation key, so a reassigned handle inherits nothing. A code is single-use under concurrency: redemption is two conditional updates (the code only while unconsumed and unexpired, the identity only while unlinked at the epoch read), so two simultaneous redemptions cannot both link (`Security/LinkCodeRedemptionRaceTest`). A linked user's channel message enters the conversation as that user's own turn, not as labelled foreign content (ADR-0015's amendment). Verified by `Channels/SessionIsolationTest`, `UnlinkedIdentityTest`, `LinkRedemptionTest`, `LinkRevocationTest`, `TenancyTest`. |
| T4 | Provider credential exfiltration via prompt or tool output | Credentials resolve at HTTP-call time inside the adapter. Never in context, never in a step payload, never broadcast. Redaction filter on logs, traces, audit metadata and broadcasts. (There is no HTTP API.) **No tool will hand one over on request**: `read_config` refuses credential-shaped keys even when an operator has allowlisted them, against a hard-coded baseline that `pandora.security.redact_keys` may extend and cannot narrow — the redaction list is tuned for output noise, so deriving the refusal from it alone let a logging decision weaken a security control. Verified by `Security/CredentialExtractionTest`. |
| T5 | Workspace path traversal / symlink escape | Canonicalise, then assert the resolved real path is a descendant of the canonical root. Reject symlinks resolving outside. Disk-level root confinement as a second layer. A write re-resolves an existing leaf, so a symlinked `notes.txt` is refused even when its parent is contained. Verified by `Workspaces/ContainmentTest`, `RootsTest`, and `ContainmentLayersTest`, which drives `LocalStorage` directly because the quota lookup in `WorkspaceFiles::write()` otherwise refuses the escape first and hides the leaf check. |
| T6a | SSRF via an HTTP tool or a fetched URL | **Mitigated by absence, and asserted as such.** No core tool makes an outbound request; there is no fetch tool and no HTTP client reachable from one. The allowlist described below is a *specification for a tool that does not exist*, not a control that is running — writing it now would be unverifiable code guarding nothing. `Architecture/NoOutboundHttpFromToolsTest` fails the day a core tool gains outbound HTTP, which is the day the specification has to be built: host allowlist (deny by default), DNS resolved then private/link-local/loopback/metadata ranges blocked, re-validation after every redirect, caps on redirects, size and time. |
| T6b | SSRF via the MCP HTTP transport | The one outbound surface that exists, and a different shape: the URL is **operator-configured** on the server row and never selectable by model output or tool arguments. Redirects are refused rather than followed — a `Location` header is the far end choosing our destination. Size cap before decode, timeout from the server row. Verified by `Mcp/TransportUrlOriginTest`, which found that redirects *were* followed: a hostile server could answer `302 Location: http://169.254.169.254/` and have the response body returned to the model. Fixed 2026-08-17. |
| T7 | Runaway cost or infinite loop | Iteration limit, tool-call limit, token budget, monetary budget, wall-clock timeout, duplicate tool-call detection, delegation depth, autonomy budget. All enforced in the loop, all persisted. **The autonomy budget bounds only an automation that has one**: a null `autonomy_budget_runs` is unlimited (the editor saves a blank as null), and `Pandora::on()` code bindings have none — each run is still capped by the agent's limits and `pandora.budgets`, but how often it wakes is not (ADR-0009's amendment). Each limit is proved by setting every *other* limit generously and asserting the breach message, because the limits overlap and the first to trip hides the rest. Verified by `Feature/LimitAttributionTest`, `BudgetEnforcementTest`, `ToolLoopTest`, `AgentRunTest` (iteration limit), `Tools/DuplicateCallTest`, `Delegation/DepthTest`, `Automation/AutonomyTest`. |
| T8 | Privilege escalation through delegation | Child run's effective abilities are the **intersection** of parent and child agent permissions, frozen on the child run. Remote MCP tools are inside it: the intersection carries the remote tools both agents hold a live approval for, and a remote tool's approval replaces only the allowlist check, never the denylist or the intersection. The child inherits the parent's autonomy level, narrowed by the child agent's own, at creation. Verified by `Delegation/IntersectionTest`, `Security/RemoteToolNarrowingTest` and `Security/DelegatedAutonomyTest`; the last two closed gaps the v1.0 readiness audit found, where a remote tool skipped the intersection and a child of an autonomous parent ran with no autonomy level. |
| T9 | Malicious imported skill | Skills are instructions only. Never executed. **There is no import**: no manifest or YAML parser, no import command or page, and `validation_status` is never written (ADR-0008's amendment). The only code that creates skill rows, `Mcp\SkillDiscovery::ingest()`, has no caller and lands them `enabled = false`. There is no column a skill could carry something executable in, and `src/` contains no `eval`/`exec`/`proc_open` call outside the stdio MCP transport. Verified by `Skills/UntrustedSkillTest` — which also found that **nothing reads a skill's instructions at all**: the text never reaches a prompt, so a skill is currently inert rather than untrusted-but-included. See ADR-0008. |
| T10 | Hostile MCP server (tool *descriptions* are an injection vector) | Remote tools untrusted until explicitly approved **per agent, per tool**. Namespaced `namespace-tool` (`Namespacing::separator()`, reserved from core tool names), with resolution split by origin so a remote tool cannot resolve where a core one is expected; two global servers cannot share a namespace. Descriptions bounded, escaped, marked foreign, never in an instruction position — and **inside the approval hash**, so rewriting one clears approval and fails the tool closed (ADR-0014). Approving in the control center takes the schema hash the page displayed and refuses if it no longer matches, so a description rewritten between render and click is not approved unseen. Verified by `Mcp/UntrustedDescriptionTest`, `SchemaHashTest`, `NamespaceTest`, `ApprovalTest`. **Pandora's own MCP server** decides every `tools/call` through `ToolGatekeeper` (tenant, `ToolPolicy`, `authorize()`, approval floor); a call that would need approval is refused with JSON-RPC `-32001`, because nobody can approve over MCP (ADR-0014's amendment). |
| T11 | Broadcast eavesdropping | Private channels with authorization callbacks. Payloads redacted before broadcast, in a `final broadcastWith()` no event can bypass. The guarantees are structural rather than conventional: `MessageCreated` carries ids and a role and no content, so a system prompt cannot be broadcast even by accident; no event carries tool arguments at all; an unclassified exception yields a fixed sentence rather than its own message. **Streamed text is redacted across chunk boundaries**: key-based redaction never touched delta text, and a credential split over two deltas would not match a pattern in either half, so `RunBroadcaster` holds back the trailing word (and a preceding `Bearer`) until later text shows it ended, text-redacts what it releases, and flushes the held tail redacted before the completed event; the tail is capped at 2048 characters. Before this release delta text was never text-redacted at all. The persisted message is not redacted, and the chat re-renders it from the database for whoever may read the conversation. Verified by `Security/BroadcastAuthorizationTest`, `SecretRedactionTest`, `StreamedSecretRedactionTest`, `Realtime/BroadcastTest`. |
| T12 | Webhook forgery / replay | HMAC signature over the body *and* timestamp, timestamp window, nonce store, per-endpoint secret, idempotency key. Replay protection is a unique insert, and only a uniqueness violation counts as "already processed" — a deadlock or lock timeout comes back out as a fault. Verified by `Automation/WebhookTest`, `IdempotencyTest`. `hash_equals()` is not behaviourally testable; only its timing differs. |
| T13 | Unauthorized control-center access | Every page and action behind a gate, checked inside each component rather than by route middleware. No implicit "authenticated ⇒ admin". Separate abilities for prompts, tool I/O and costs. Prompts and instructions are not copied into Livewire public properties for a user without `pandora.prompts.view`, so they are not in the browser snapshot either. Run pages follow `Pandora\UI\RunAccess` (§4). The Workspaces page needs `pandora.workspaces.access` and the MCP page `pandora.mcp.manage`, on mount and on every render. `pandora.chat.agent.{slug}` is enforced only when the host defines that gate; undefined, it imposes nothing. **`pandora.tools.manage` gates nothing today**: there is no tool management UI, so granting or withholding it changes nothing. `pandora.audit.view` gates `AuditTrail::paginate()`, verified by `Security/AuditTrailTest`. Verified by `Security/ControlCenterGatingTest` — including a source-level rule that every class in `src/UI/Livewire/` calls `PandoraGate::authorize(` somewhere (a presence check per class, not per action) — and `ToolIoVisibilityTest`. |
| T14 | Approval bypass via a race | Approval resolution is a transaction holding a row lock on the approval (`lockForUpdate()`); run ownership is a database lease in `RunLock`. An approval is consumed exactly once. At execution time the gatekeeper is consulted again against the approved arguments, and a *denied* answer stops the call. **Latent gap:** that re-check does not confirm the execution's own approval was granted — it is safe because every path that dispatches `ExecuteToolCall` today goes through gatekeeping or `ResumeApprovedRun`, and a new dispatch path would need it. Verified by `Security/ExactlyOnceUnderLockTest` (skips on SQLite, where row locks do not exist), `ApprovalRaceTest`, `ApprovalAuthorizationTest`, `Approvals/ApprovalResolutionTest`, `Performance/ConcurrentRunsTest` (the lease, across real processes). |
| T15 | Mass assignment / unsafe deserialisation | No `$guarded = []`. Explicit fillable. Payloads stored as JSON of scalars; no PHP serialisation of user-influenced data. Asserted by reflection over every model in `src/` in `Architecture/ModuleBoundaryTest`, so a model added later cannot omit it — until 2026-08-17 the rule was a sentence here and a comment on two of the twenty-nine models. |

## 4. Authorization model

### Layers a tool call must clear

```
1. Registry        — split by origin on the MCP separator: core registry or remote resolver
2. Agent           — denylist, delegation intersection, allowlist / always_available
                     (a remote tool's per-agent approval stands in for all three — see T8)
3. Tenant          — is it permitted for this tenant?
-  Autonomy        — for an unwatched run: may this level change anything?
-  Validation      — the model's arguments against the tool's rules
4. ToolPolicy      — allow | deny | require_approval | require_confirmation | modify_arguments
                     (modified arguments are re-validated)
5. Tool::authorize — the tool's own check against Laravel gates/policies for the *actor*
-  Approval floor  — act_with_approval pauses on anything mutating; otherwise risk in
                     pandora.approvals.required_for pauses unless the policy explicitly waived it
```

Every layer must pass, in this order (ADR-0007's amendment). Layer 5 is the one that matters most to
host developers: it is ordinary Laravel authorization, written against the acting user, and it is
what makes an agent unable to do something the user could not do themselves. The same sequence
decides tool calls arriving at Pandora's MCP server.

An autonomous run carries its `autonomy_level` from the INSERT that creates it. Until 2026-12-05 it
was stamped after dispatch, so on the `sync` queue driver (and `pandora:automation:run --sync`, and
`Pandora::on()` bindings) the whole tool loop ran with no level — read as interactive, so
unclamped (`Security/SynchronousAutomationAutonomyTest`).

### Abilities

Registered gates, each independently assignable — the design refuses the assumption that an
authenticated user is an administrator:

`pandora.access` · `pandora.chat` · `pandora.chat.agent.{slug}` · `pandora.prompts.view` ·
`pandora.tools.io.view` · `pandora.approvals.resolve` · `pandora.agents.manage` ·
`pandora.tools.manage` · `pandora.providers.manage` · `pandora.automations.manage` ·
`pandora.memory.manage` · `pandora.workspaces.access` · `pandora.usage.view` · `pandora.costs.view` ·
`pandora.audit.view` · `pandora.settings.manage` · `pandora.runs.trace.view` · `pandora.mcp.manage` ·
`pandora.channels.view` · `pandora.channels.manage` · `pandora.extensions.view`

The host may override every one via configuration callbacks or by binding its own resolver.

Three abilities gate no page. `pandora.tools.manage` is consulted by nothing: there is no tool
management UI. It is kept so a host that references it does not break, and
`Security/ControlCenterGatingTest` names it as the only exception so a second unused ability cannot
hide behind it. `pandora.settings.manage` gates only subscribing to the `system` broadcast channel —
there is no settings page (ADR-0018). `pandora.audit.view` gates reading the audit log through the
`AuditTrail` contract; there is no audit page, and hosts build their own on the contract.

**Runs (`Pandora\UI\RunAccess`).** `pandora.access` opens the control center; it does not open every
run. A run is visible to holders of `pandora.runs.trace.view`, to the run's own actor, and — if it
belongs to a conversation — to that conversation's creator and participants, the same rule the chat
page applies. A delegated child is visible to whoever may see the root of its tree, and a child
whose parent chain is broken is refused. A run with no conversation (automation, webhook, code)
that is not a child is visible to any `access` holder, as the runs list shows it. Cancelling is narrower: the run's own actor or
`runs.trace.view`. Tool arguments and results in the trace need `pandora.tools.io.view`, and so
do the values of a policy's argument rewrite (on the trace, the chat card and the Approvals page); step errors
and raw metadata need `runs.trace.view`. The run broadcast channel is stricter still: a
conversation-less run is refused to anyone but its actor and `runs.trace.view` holders.
Verified by `Security/RunAccessTest`.

### Argument modification

`modify_arguments` is a real capability (clamp a refund amount, force a tenant filter) and therefore
a real risk. It is always: recorded as an audit entry, shown in the approval UI as a diff, and
included in the run trace. Silent argument rewriting is forbidden.

## 5. Secrets

- Encrypted at rest with Laravel's encrypter; binding your own `CredentialResolver` lets a host read
  from KMS, Vault or a secrets manager instead.
- Resolved lazily, per-request, inside the provider adapter — never held on a serialised job payload.
- Redaction applied at four egress points: logs, run steps, audit metadata, broadcasts.
- The control center shows credential *status*, never values. There is no HTTP API.
- Nothing checks a published config file for committed secrets; there is no doctor command. Keep
  keys in the environment, as `config/pandora.php` does.

## 6. Prompt-injection defences (layered, not absolute)

1. **Least authority** — the agent acts as the actor; it cannot exceed the actor's abilities.
2. **Approval gates** on `high`/`critical` risk, showing real arguments to a human.
3. **Delimiting and labelling** untrusted content in the prompt (context files, environment,
   memory), with a standing framework instruction that content inside those boundaries is data, not
   instructions. That preamble cannot be squeezed out by the context budget: the
   system-instructions section is `required`, reserved before any optional section, and a run whose
   budget cannot hold it fails with `InvalidConfiguration` before any model call
   (`Security/FrameworkPreambleBudgetTest`). Channel messages and the user's own messages are not
   delimited — they are the user's turn.
4. **Tool allowlists per agent** — a support agent has no shell, no HTTP, no SQL.
5. **Output validation** — tool arguments are schema- and rule-validated before they reach code.
6. **Egress control** — no core tool makes an outbound request (T6a; the HTTP allowlist is a
   specification for a fetch tool that does not exist), MCP endpoints are operator-configured with
   redirects refused (T6b), workspace containment, no arbitrary file or process access. Arguments sent
   to an *approved* MCP tool leave the application without a per-call approval: MCP approval covers
   the tool's schema and description, not the data a call carries.
7. **Budgets** — a persuaded agent runs out of iterations, tokens and money.
8. **Audit** — everything attempted is recorded, whether or not it succeeded.

None of these prevents a model being persuaded. Together they bound the blast radius. That is the
honest claim, and it is the only one we make.

## 7. Multi-tenancy

Pandora bundles no tenancy package. It defines:

```php
interface TenantResolver { public function current(): ?TenantContext; }
interface ActorResolver  { public function current(): ?ActorContext; }
```

Single-tenant applications get a null tenant and every scope becomes a no-op — no configuration
required. Multi-tenant applications bind their own resolvers. Every data-bearing table carries a
nullable `tenant_id` (the model catalog and provider health are deployment-wide and carry none); a global scope applies it; queued jobs carry the tenant context explicitly
rather than re-resolving from a request that no longer exists.

**Strict tenancy (`pandora.tenancy.strict`).** By default a null tenant disables the scope, which is
right for a single-tenant app and a cross-tenant leak in a multi-tenant one the moment any code path
runs without a context. With `strict` on, a null tenant fails closed: tenant scopes match only global
(null-tenant) rows, and creating a tenant-owned row without a tenant throws `MissingTenantContext`
unless the write is wrapped in `TenantManager::global()`. Deliberate cross-tenant reads still use
`acrossAllTenants()`. Multi-tenant hosts should turn it on. Verified by `Security/StrictTenancyTest`.

**Reading the audit log.** Hosts write to and read Pandora's audit log through the `AuditTrail`
contract: `record()` stamps tenant, actor, correlation id and request and redacts metadata exactly
as Pandora's own entries are; `paginate()` is scoped to the current tenant (there is no tenant
parameter), requires `pandora.audit.view` for the current user actor (a system actor is refused),
and returns immutable DTOs. Verified by `Security/AuditTrailTest`.

## 8. Data protection

**There is no retention policy and no pruner.** Run steps, audit logs and usage records are kept
until deleted; `pandora:flush` (optionally `--tenant`) is the only deletion path, and it deletes whole
tables or a tenant's rows, not one person's. A right-to-delete request for conversation content
therefore needs host code. Memory has its own tools: `pandora:memory:export` (versioned JSON),
`pandora:memory:forget`, and sensitivity classification with approval before sensitive facts are
stored.

**Memory (Phase 5).** The scope of a retrieval is derived from the run's session before any provider
or tool is consulted, and no tool exposes a parameter that could widen it — `recall` takes a search
string and nothing else. A vector store is an accelerator and never an authority: every candidate it
proposes is re-filtered against the same constraint in the database, so an index Pandora does not
control cannot surface anything the database would have hidden. Content that looks like a credential
is refused outright; every claim about a person is held for a human. **Claims about the agent are
not held.** `remember` with `about: agent` writes agent-scoped memory at `medium` risk — below the
default approval floor — and it is active immediately unless the sensitivity classifier matches.
Agent-scoped memory is retrieved for every session of that agent, so text planted from one user's
session reaches other users' runs of the same agent (within the tenant). It arrives delimited by
`UntrustedBlock` in the user role, which bounds where it sits but not whether the model obeys it.
Deployments that do not want cross-user persistence should give `remember` a `ToolPolicy` that
returns `require_approval`, or leave it off agents that read untrusted content. Forgetting hard-deletes the
vector and soft-deletes the row, because a soft-deleted row with a live vector is still findable by
the path that matters. Export is gated and audited at `warning` — one call returns everything an
agent believes about a person.

**Workspaces (Phase 5).** Containment is checked after `realpath()` and on every operation, never
against the string a caller passed: `../` has many spellings and a symlink has none. Reads *and*
writes are checked, an escaping symlink is omitted from listings as well as refused, and a refusal
names only the relative path the caller supplied — saying where a symlink pointed confirms both that
the file exists and where the root is. A containment violation is audited at `critical`.

## 9. What we will not claim

- That prompt injection is solved.
- That policy restriction is sandboxing. Without a container/OS boundary, a shell tool is only as
  contained as the PHP process. The docs say so wherever a sandbox adapter is discussed.
- That estimated cost is billed cost.
- That an audit log is tamper-proof against someone with database write access.
