# Support Statement — v1.0 (draft)

> What Pandora supports, what it excludes by design, what is safe only for a single trusted
> operator, and what it ships **untested**. Read the untested section before you depend on Pandora
> in production.
>
> This is a draft for v1.0. It describes the `release/v1-readiness` branch, not a tagged release.
> The latest tag is v0.2.2. Phase 9 criterion 33 asks for this document, and it should not be
> ticked until a reviewer agrees that every claim below matches the code.

## What the version number will mean

At `1.0.0` the public API becomes a promise. Breaking changes will need a major version, and
`CHANGELOG.md` will carry an upgrade instruction for each one. Until then, minor versions below
`1.0.0` may break things, and the CHANGELOG says so where they do.

`1.0.0` is defined, not aspirational. It is when every criterion in
`docs/development/phase-9-acceptance.md` is met. The most important of them is met: **each of the
fifteen threats in `docs/architecture/security-model.md` has a test that fails when its mitigation
is removed.** That was finished in v0.1.4.

**Where the phase stands.** 31 of 34 criteria are accepted
(`docs/development/phase-9-acceptance.md`). Three remain:

- **22 and 23** (skip counts asserted, the full matrix green) are implemented: the JUnit assertion
  script, `CiRequirements` and the driver check. Neither is ticked until a run on GitHub shows every
  leg green, because no server-database or MinIO leg could be run where they were built.
- **34** is a walkthrough that a person drives. Nothing on this branch can tick it.

A green matrix on GitHub takes the phase to 33 of 34. The human walkthrough is the last criterion, and `1.0.0` waits for it.

## Supported

**Runtime.** PHP 8.3 and 8.4. Laravel 13.

**Databases.** SQLite, MySQL 8.4, MariaDB 11 and PostgreSQL 17, each a CI leg on every push. Each
server leg must now prove it ran on the driver it names (`Database/MatrixLegTest`) and skipped
exactly the number of tests it declared (`bin/ci/assert-junit.php`). See the status note above:
criterion 23 still needs an observed green run on GitHub.

**Vector storage.** pgvector, which has its own CI leg, and a database-backed store that works on
every supported engine.

**Object storage.** Any S3-compatible endpoint, exercised in CI against real MinIO. It is
deliberately not exercised against `Storage::fake()`, which is the local driver wearing an object
store's name. MinIO no longer distributes community builds, so CI builds one pinned release from
its archived source.

**Providers.** Any OpenAI-compatible HTTP API, plus Anthropic and Gemini natively. Every text driver
the Laravel AI SDK ships is reachable through the `laravel-ai` adapter (`laravel/ai`, suggested).
Function names are asserted against the grammar OpenAI and Anthropic share.

**Deployment shape.** A Laravel application with a queue worker and the scheduler running. Pandora
registers its own scheduler entry for automations. One operator runs it, either for one
organisation or for several tenants of that operator. Tenancy is opt-in. Multi-tenant hosts should
turn on `pandora.tenancy.strict`, so a missing tenant fails closed. See the boundary note at the end.

## Excluded by design, not deferred

These are decisions with reasons, not gaps waiting on a schedule.

**An extension marketplace, remote install, or remote extension updates.** Extensions arrive through
`composer require` and nothing else. Pandora has no update check and no install button. A
structural test fails if a route, a command or a network call appears on that surface. A UI that can
install code is a UI where an authorization bug becomes arbitrary code execution (ADR-0016).

**Skill execution.** Imported skills are instructions. They are never executed, and install
instructions embedded in them are never run (ADR-0008). Today skill text reaches no prompt at all.

**Approval decisions from a channel.** A channel may be *told* an approval is waiting. It cannot
carry the decision. An approval is a human authorizing a specific call with the real arguments in
front of them.

**Approval over MCP.** Pandora's own MCP server refuses any call that would need approval or
confirmation (JSON-RPC `-32001`), because nobody on that surface can give either. A host that wants
a risky tool callable over MCP must waive approval for it in its `ToolPolicy`.

**Inferring a host user from a channel-supplied identity.** No email match, no username match, no
external ID match. Linking requires a code issued into the channel and redeemed in an authenticated
host session (ADR-0015).

**An HTTP fetch tool.** None of the fifteen built-in tools makes an outbound request, and an
architecture test keeps it that way. The SSRF controls described in the threat model are a
specification for a tool that does not exist yet. They are not a running control. This is stated
plainly because the threat model reads as though they are deployed.

## Single-operator only

**Pandora is built for multiple tenants of one trusted operator.** Tenancy, sessions and actor
authorization exist to stop one tenant's data reaching another tenant's agent, and they are tested
for that.

It is **not** a boundary between mutually adversarial operators sharing one installation. Some of
what follows is deployment-wide by design:

- `ToolPolicy`, the tool registry and the MCP server allowlist
- the model catalog and provider health
- extensions
- channel accounts, where each platform account belongs to exactly one tenant (see below)

If your tenants are adversaries who can each configure agents, tools, MCP connections and
extensions, run separate installations. Every comparable product carries the same constraint. It is
stated here so you do not discover it later.

Two consequences that are easy to miss:

- **One channel account maps to exactly one tenant.** `pandora_channel_accounts` is unique on
  `(channel, external_id)`. One Slack workspace can therefore be connected to one tenant, never
  shared between two.
- **Webhooks under strict tenancy need host middleware.** An inbound webhook has no session, so no
  tenant is resolved unless the host resolves one. With `tenancy.strict` on, the webhook lookup sees
  only global automations, and a tenant's webhook automation answers 404. A multi-tenant host with
  strict tenancy must resolve the tenant for `/pandora/webhooks/*`, for example from the host name
  or a path segment. Do it in its tenant resolver, or in middleware listed in
  `pandora.automation.webhooks.middleware`.

## Shipped untested: the honest part

Each item below is a real gap: code that ships, or a situation that can occur, where no test or
walkthrough proves the behaviour. None of them is a plan waiting to happen. If one becomes a plan,
it is named in `docs/development/phase-9-acceptance.md`.

### Concurrency that only exists between processes

- **Two channel identities interleaving on one account in real time** (Phase 8 walkthrough §5).
  The walkthrough needed a second Slack account that did not exist. `Channels/SessionIsolationTest`
  asserts that two participants resolve to two sessions. The walkthrough drove the *sequential* case
  against a real workspace: relinking to a different host user, with nothing inherited. The
  untested case is narrow: two linked identities interleaving in real time. A defect there would be
  a race in session resolution, not a wrong isolation key.
- **The cross-process cache lock.** `RunLock` has two mechanisms and documents the database lease as
  the authority. `Performance/ConcurrentRunsTest` proves the lease across real concurrent processes.
  The cache lock in front of it is not proved, because the suite runs `CACHE_STORE=array`, which is
  private to each process. A host on Redis or Memcached gets a real cross-process cache lock that
  nothing here asserts. The layer beneath it, the one that decides, is asserted.
- **Two schedulers ticking at once.** An occurrence is claimed by a unique insert, so two schedulers
  should converge on one run. That claim race is proven in one process, by calling the dispatcher
  twice. No test runs two scheduler processes against one database.
- **The row-lock path of message and step sequence allocation.** `MessageWriter` and
  `RunStepRecorder` lock the parent row with `lockForUpdate()` before reading `max(sequence)`, and
  retry when the unique index refuses an insert. SQLite compiles `lockForUpdate()` to nothing, so
  locally only the retry is proven. The MySQL and PostgreSQL legs run the code, but no test makes
  two writers contend for the lock.

### Realtime

- **Live updates in a real browser against Reverb are verified by hand only.** The control center
  polls by default. It updates live when broadcasting is on and the host names its own Echo client
  (`pandora.ui.vite` / `PANDORA_UI_VITE`, or `pandora.ui.head_view`). The suite asserts the seams:
  what the layout emits in each mode, the listener names and their channel prefix, the poll
  attributes, the channel authorization and the redaction. It cannot open a websocket: no CI leg
  runs Reverb, and the suite has no JavaScript runner. The inline scripts (the delta append, the gap
  refresh, the fallback timer and the refresh on reconnect) have no automated test. The manual
  checklist is section 1 of `docs/development/phase-9-walkthrough.md`.
- **The saved assistant message is not redacted.** Streamed deltas are redacted across chunk
  boundaries before they are broadcast (`Security/StreamedSecretRedactionTest`), and so is every
  other broadcast payload. The message row keeps the raw text, and after `assistant.completed` the
  chat re-renders it from the database for whoever may read the conversation. Only the broadcast
  path is redacted.
- **The runs list polls in both modes.** It has no listener, because there is no per-list channel
  short of the tenant channel.
- **Live pages still poll while connected**, as a safety net at four times
  `pandora.realtime.poll_interval_ms`. The factor is a constant in the layout script, not config.
  The fallback's connection check knows the pusher-protocol connector (Reverb, Pusher, Ably's
  compatibility mode) and socket.io; under any other connector the pages poll at the normal
  interval.

### Delivery to the outside world

- **Real mail delivery of `AutomationDisabled`.** The notification sent when an autonomy budget
  disables an automation is asserted with `Notification::fake()`. Whether a host's mail transport
  delivers it is untested.
- **Core ships no channel adapter.** The only `Channel` implementation in this package is
  `Pandora\Testing\FakeChannel`. The Slack reference extension (`michal78/laravel-pandora-slack`)
  lives in its own repository and is not installed by core's CI. Against a real Slack workspace it
  has been exercised only by the Phase 8 walkthrough.
- **Real MCP servers.** CI has no MCP server to talk to. The Phase 6 walkthrough drove a real HTTP
  server and a real stdio server once, before the client spoke the lifecycle. The client's
  handshake (`initialize`, session id, event-stream answers, newline-framed stdio) is tested only
  against a strict stub server and a strict HTTP fake written from the spec, not against a real
  server; the Phase 9 walkthrough (§9.1) is where that happens. The MCP server handshake
  (`initialize`, `ping`, notifications) is tested against the controller, not against a real MCP
  client.

### Databases and storage

- **Renaming the pgvector index with a non-default table prefix on a live PostgreSQL.** Migration
  `000031` renames the legacy `pandora_embeddings_vec_idx` when `table_prefix` is not `pandora_`.
  SQLite proves only the name derivation. The pgvector leg runs the default prefix, where the
  migration does nothing by design. No leg runs a second prefix against a live server.

### Shipped but not wired

These classes ship, carry tests, and are never called by anything in the package.

- **`Mcp\HealthProbe::probe()` is unscheduled.** No command, job or scheduler entry calls it. An MCP
  server's health changes only when `pandora:mcp:discover` runs, which now records success and
  failure through the probe's counters. A server marked unhealthy stays unhealthy until the next
  discovery succeeds. Schedule `pandora:mcp:discover` if you want servers to recover on their own.
- **`Mcp\SkillDiscovery` is unwired.** Nothing invokes it: not `pandora:mcp:discover`, not a
  command, not a schedule. No skill is ever discovered from an MCP server.
- **`Context\Summariser` is unwired.** It can decide when a session is due a summary and store one,
  but no job, command or context provider calls it. No conversation summary is ever produced. Long
  conversations rely on the context budget, which drops the oldest history and records the omission.
- **Observations never expire.** `ObservationManager::expire()` exists and nothing calls it, so an
  agent's proposal with an `expires_at` stays `pending` until a person promotes or dismisses it.

### Abilities that gate nothing

An operator who grants or withholds these sees no difference, and cannot tell that from outside.
They stay in the config because deleting a published key would break a host that references it.

- **`pandora.tools.manage`** is declared and read nowhere. The Tools page is read-only, so no tool
  can be changed from the UI.
- **`pandora.settings.manage`** authorizes only the `pandora.system` broadcast channel. No event
  broadcasts on that channel, and there is no settings page.
- **`pandora.audit.view`** has no page. It gates `AuditTrail::paginate()`, the public contract hosts
  use to read the audit log, and nothing else. The control center shows no audit records.

### Other gaps

- **Most Laravel AI SDK drivers.** The `laravel-ai` adapter passes the shared provider contract
  through the SDK's `anthropic` and `openai-compatible` drivers, on the native adapters' own recorded
  fixtures. Every other SDK driver (Bedrock, Azure, Mistral, Groq, xAI, DeepSeek, Cohere) is
  reachable and untested here. The SDK's `gemini` driver speaks a different Google API from the one
  the fixtures describe, so use the native `gemini` adapter for Gemini. Health for these connections
  is always *unknown*, because the SDK has no reachability probe and a paid completion is not an
  acceptable one.
- **Retrieval quality on the default embedding provider.** `HashEmbeddingProvider` hashes tokens
  into buckets. The vector path (contract, store, cache, scope re-filter, pgvector adapter) is real
  and tested. The semantics are not: it will never put "car" near "automobile". Configure a real
  embedding provider for anything that depends on recall.
- **Whether a host's tenant resolver is wired where Pandora expects.**
  `Security/HostResolverTenancyTest` proves that Pandora consults a bound resolver. Whether yours
  resolves the right tenant from a subdomain, session or path is host code, and was never Pandora's
  to prove.

### Known limitations that ship in v1.0

Found by running every guide's commands for the readiness audit, and left unfixed on purpose: each
is a missing feature rather than a broken guarantee, and each is documented where it bites.

- **Skill instructions reach no prompt.** No context provider reads attached skills, so a skill is
  inert end to end (see *Excluded by design* above).
- **Event and webhook payloads do not reach the model.** An automation run starts from its
  configured prompt; the triggering payload is stored in the run's metadata, which no context
  provider reads.
- **`withContext()` stores metadata the model never sees.** Only channel routing reads it.
- **Workspace-scope memory cannot be written**, and `global` memory has no operator write path. Agents
  write `person`, `agent` and `conversation` memory through `remember`.
- **The memory console commands need an actor that passes the memory gates.** With the default gates
  a console session is refused; a host grants them.
- **`using($provider)` without a model is ignored by the router.** Name both.
- **A refused context file is skipped without a trace entry**, despite the code comment saying it is
  recorded.
- **Stalled runs are reported, not recovered.** `pandora:status` lists them; an operator cancels or
  re-dispatches.

The full inventory of what the suite's fakes structurally cannot prove is
`docs/development/fake-boundaries.md`.

## History

Earlier versions of this statement were titled by release. Through v0.2.2 it said the threat audit
was the main reason for `0.x`. That audit finished in v0.1.4. It found a live SSRF in the MCP HTTP
transport, untrusted content able to close its own delimiter inside a system message, a config
allowlist that could publish a credential, and a provider-health insert race that could fail a
healthy run, along with fourteen controls whose removal no test would have noticed. The v1.0
readiness audit after v0.2.2 found more, listed in the CHANGELOG under **Unreleased**. Among them:
the MCP server decided calls outside the gatekeeper, runs were viewable and cancellable by any
user, and automations on the `sync` queue ran without an autonomy clamp.

Report security issues per `SECURITY.md`. Do not open a public issue.
