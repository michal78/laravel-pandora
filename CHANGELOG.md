# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

> **The heading below is the release trigger.** `.github/workflows/release.yml` reads the first
> `## vX.Y.Z` heading in this file, and if no tag of that name exists, tags the commit and publishes
> a GitHub Release with that section as the body. Cutting a release means editing this heading and
> merging to `master` — there is no other button.


## Unreleased

### Added

- **Strict tenancy (`pandora.tenancy.strict`, env `PANDORA_TENANCY_STRICT`, default off).** With it
  on, a missing tenant fails closed: tenant scopes match only global (null-tenant) rows instead of
  every tenant's, and creating a tenant-owned row without a tenant throws the new
  `MissingTenantContext` exception. Intentional global writes go through the new
  `TenantManager::global()`; deliberate cross-tenant reads keep using `acrossAllTenants()`.
  `pandora:status` reports `enabled (strict)`. Multi-tenant hosts should turn it on.
- **`Pandora\Contracts\AuditTrail`** (bound to `Pandora\Audit\EloquentAuditTrail`): the public
  way for a host to write to and read Pandora's audit log. `record()` stamps tenant, actor,
  correlation id and request and redacts metadata like Pandora's own entries; `paginate()` filters by
  action prefix, actor, target, run, severity and time range, is scoped to the current tenant, and
  requires the current user actor to hold `pandora.audit.view`. Entries are returned as immutable
  `AuditEntry` DTOs in an `AuditPage`.

- **`Pandora\Agents\AgentManager`**: the public way to create, update and delete database-defined
  agents. New agents start disabled and observe-only unless the caller says otherwise; slugs are
  unique per tenant including soft-deleted agents; fields owned by a definition class, and deleting a
  class-defined agent, are refused with the new `AgentChangeRefused`; unchanged values are ignored;
  every change is audited with before and after; the registry is flushed. It authorizes the current
  actor (`agents.manage`, plus `prompts.view` for instructions) unless called with `authorize: false`.
  The control center's agent pages now use it instead of writing the model themselves.

- **Skills reach the prompt.** The new `SkillsContextProvider` (registered in the default
  `context.providers`) includes an agent's attached skills: only enabled, valid skills whose
  attachment is enabled, as untrusted text in the user role inside an `UntrustedBlock` the skill
  cannot close, never in the system position, capped by `pandora.skills.context.max_skills` (10)
  and `max_chars_per_skill` (8000). Until now nothing read a skill's instructions (ADR-0008
  amendment, T9).
- **Per-locale skill variants.** Skills gain a nullable `locale` (migration
  `0001_01_01_000031_add_locale_to_pandora_skills_table`); rows sharing slug and version are
  variants. The provider uses the variant for the run's locale (exact tag, then language), else the
  default.
- **Run locale.** `PendingAgentRun::locale('da')` stores a validated BCP 47 tag on the run;
  `Run::locale()` reads it back (re-validated). `EnvironmentContextProvider` reports it instead of
  the worker's `app.locale` and tells the model to answer in it.
- **`Pandora\Skills\SkillManager`**: create skills, put locale variants, update, delete (with
  variants, detaching agents), attach and detach. Audited; authorizes `agents.manage` and
  `prompts.view` unless `authorize: false`.

- **`Pandora\Tools\Http\EgressClient`: egress-controlled HTTP for tools (T6a).** The SSRF control
  the security model specified now exists, for host tools that call out (connectors). Deny by default
  through a per-tool `EgressPolicy` written in code (exact hosts or `*.` subdomain wildcards); https
  only; every resolved address must be public (loopback, private, link-local and cloud metadata,
  CGNAT, reserved, unique-local, IPv4-mapped and NAT64 ranges refused); the connection is pinned to
  the vetted address with `CURLOPT_RESOLVE` against DNS rebinding; redirects are never followed
  automatically but checked hop by hop, with credentials dropped when the host changes; size cap
  enforced during the download and on the result; connect and total timeouts. DNS goes through the
  new `Pandora\Contracts\HostResolver` (default `DnsHostResolver`), so tests can feed hostile answers.
  Refusals raise the new `EgressDenied`, which names the requested host and never the address.
- **Approval routing.** `approvals.resolve` is now checked with the `Approval` as the gate argument
  (`Gate::define('pandora.approvals.resolve', fn ($user, ?Approval $approval = null) => ...)`), so a
  host can decide who may approve which tool, project or risk. Gates that ignore the argument behave
  as before.

### Fixed

- **`AgentRegistry` could hand one tenant's agent to another.** The registry is a singleton, and its
  cache was keyed by slug alone, though slugs are unique only per tenant. In a process that served
  more than one tenant (a queue worker, a console loop, Octane), the second tenant to resolve a slug
  received the first tenant's agent, and class definitions synced in the first tenant were never
  synced into the next one. The cache and the sync state are now keyed by tenant.
  `Security/AgentRegistryTenancyTest` fails with the old keying.

### Changed

- `pandora.audit.view` now gates something (`AuditTrail::paginate()`), so `tools.manage` is the only
  configured ability that gates nothing. `ControlCenterGatingTest`, the security model, the support
  statement and the roadmap say so.

**Upgrading:** publish and run the new migration (`php artisan vendor:publish --tag=pandora-migrations`,
then `php artisan migrate`). A published `config/pandora.php` must add
`Pandora\Context\Providers\SkillsContextProvider::class` to `context.providers` for skills to reach
the prompt. To use strict tenancy, add `'strict' => env('PANDORA_TENANCY_STRICT', false)` under
`tenancy`.


## v0.2.1 — 2026-11-07

A patch release with one fix. MCP discovery against Home Assistant's built-in server failed on
every attempt.

**Upgrading:** `composer update michal78/laravel-pandora`. No migrations or config changes.

### Fixed

- **MCP `tools/list` was rejected by strict JSON-RPC servers.** `HttpTransport` sent an empty
  parameter set as `"params":[]`, because PHP encodes an empty array as a JSON array. JSON-RPC 2.0
  and MCP expect an object, and Home Assistant's built-in MCP server (`/api/mcp`) answers `[]` with
  HTTP 400, so discovery reported the server as unavailable. Empty params now go out as `{}` for
  every method. Non-empty params are unchanged.


## v0.2.0 — 2026-10-30

A minor release, not a patch: it adds a provider adapter and changes how a published config is
merged. **Read "Changed" before upgrading** — one behaviour a host could have relied on is different.

Two of the fixes matter more than the feature. Cost estimates on OpenAI-compatible and Gemini
providers billed every cached input token twice, and a second `pandora:install` — which is what an
upgrade is — left `migrate` unable to run. Both were invisible to a suite that only ever started from
an empty database and only ever compared one vendor against itself; both were found by tests that
stopped doing that. Phase 9 stands at 25 of 34 criteria, with install and upgrade safety complete.

**Upgrading:** `composer update michal78/laravel-pandora`, then `php artisan pandora:install`. If a
previous second install already published duplicate migrations, the fix below says how to clear
them first.

### Added

- **`laravel-ai` provider adapter.** Reaches every text provider the Laravel AI SDK (`laravel/ai`)
  has a driver for — Bedrock, Azure OpenAI, Mistral, Groq, xAI, DeepSeek, Cohere and the rest — with
  a config entry. The SDK makes one model call at a time; Pandora keeps the tool loop, approvals, run
  steps and audit, and the tools it hands the SDK cannot be executed (ADR-0017). Credentials still
  resolve through Pandora per agent, per tenant and per deployment. It passes the shared provider
  contract suite on the native Anthropic and OpenAI-compatible adapters' own fixtures. `laravel/ai`
  is suggested, not required. See `docs/guides/providers.md`.

### Changed

- **A published `config/pandora.php` now gets new nested defaults.** Laravel's `mergeConfigFrom()`
  merges one level deep, so a host that published the config before a nested key existed — for
  example `features.channels` — did not get the default; the key was missing and the feature acted
  switched off. Pandora now merges its defaults recursively under the host's file. Lists and the
  collections `providers.connections`, `workspaces.roots` and `memory.stores` are still taken from
  the host's file whole. **Upgrade note:** if you deleted a nested *setting* from your published
  file to disable something, it now comes back with its default; set it explicitly instead. See
  "Upgrading" in `docs/guides/installation.md`.

### Fixed

- **Cached input tokens were billed twice on OpenAI-compatible and Gemini providers.** OpenAI's
  `prompt_tokens` and Gemini's `promptTokenCount` already include the cached share, and both adapters
  reported that total as fresh input *and* reported the cached share again, so
  `CatalogModel::estimate()` priced every cached token once at the input rate and once at the cached
  rate. Affected: the `openai-compatible` adapter (OpenAI, Ollama, OpenRouter and every other
  server speaking that dialect) and `gemini`. `anthropic` was correct. `input_tokens` on new usage
  records is now fresh input only, and cost estimates for prompt-cached runs go **down**. Usage rows
  recorded before this release keep their old figures; nothing is rewritten.

  **One consequence to check:** an agent's `token_budget` counts input plus output tokens, so on
  these providers it no longer counts cache reads — which is how it already behaved on Anthropic. A
  prompt-cached run on OpenAI or Gemini can now use more total tokens before the budget stops it.
  Lower the budget if it was sized with cached tokens in mind.

  Found by the
  `laravel-ai` adapter's contract leg, which normalised the same response differently.

- **Running `pandora:install` a second time broke `migrate`.** The installer recognised a host's
  already-published migrations by the pattern `*_create_pandora_*_table.php`, which eight of the 31
  do not match (the `add_*` migrations and the two `*_tables` ones). A second run published those
  eight again under new timestamps, and `migrate` — which a non-interactive install runs itself —
  failed on a duplicate column. Every packaged migration is now matched by name. **If you already
  have duplicates**, delete the newer copy of each `*_add_*_to_pandora_*` and
  `*_create_pandora_{mcp,channel}_tables` migration that has never run (`php artisan migrate:status`
  lists them as *Pending*), then migrate.

## v0.1.4 — 2026-08-25

Phase 9's threat audit continues, and **completes**. T3 first: session isolation is enforced by a
hash — seven components folded into one key — which makes it unusually auditable, because every
component is independently removable and removing one is invisible unless a test varies exactly that
component. Seven ablations, four load-bearing, two findings.

Then T5, whose criterion is the only one in the phase that names its own ablation. Ten ablations,
nine load-bearing, one finding: the control that protects a write from an escaping symlink was
unasserted, with a quota lookup refusing the escape first by accident.

**Then the suite learned to run more than one process at a time, and that carries a fix.** Four
findings so far shared one cause — a control that only exists between workers, tested by a suite that
has one — so criterion 27 was taken early. It found `RunLock`'s database lease untested and a live
defect that could fail a run.

Then T7 (nine ablations, the wall-clock limit found to have no test at all), T8 (eight ablations, the
deny half of layer 2 never exercised through delegation) and T13 (twenty-five ablations, five pages
that could lose their gate with the suite green).

**With T13 the removal audit is complete.** Every T1–T15 mitigation has now been removed, one at a
time, and the failure recorded — ten sessions of it. It produced two live security fixes shipped in
v0.1.3 and one concurrency fix here, and closed fourteen coverage gaps across ten threats. The
recurring finding never changed shape: a docblock stating a guarantee precisely, and nothing but an
accident asserting it.

### Added

- **Nine control-center gating tests** (T13), one of them architectural. `routes/web.php` requires
  authorization inside each component rather than relying on route middleware, and all eighteen
  components complied — but nothing made them, and **five could lose their gate with the whole suite
  green**: the agent, automation and run *detail* pages, the runs index, and the channel-link page.
  Every index but one had a denial test; the detail pages had none at all, which is where an index's
  one line becomes a prompt, a webhook secret or a full execution trace. The architectural test now
  asserts that every class in `src/UI/Livewire/` authorizes somewhere, so a nineteenth page cannot be
  added ungated. `ToolsIndex` also read `tools.io.view` twice with only the template flag asserted,
  not the check deciding whether schemas are assembled at all.

- **Five delegation deny-path tests** (T8). `AbilityIntersection::abilitiesOfAgent()` resolves an
  agent's tools as *granted, minus denied*, and removing the denied half left all 70 delegation tests
  green. Every existing T8 test gives the parent an ability it simply **lacks**; none gives it one
  explicitly **denied** — the carve-out idiom `Agent::deniedTools()` exists for. The escalation runs
  opposite to the one the other tests guard: ignore the deny list and the *parent* is credited with a
  tool an operator took away by name, the child intersects against that inflated set and receives it,
  and at call time the gatekeeper checks the child's policy and the frozen list, neither of which
  mentions the parent's deny list. Under the ablation the child's tool execution reads `succeeded`
  where it should read `denied` — it runs. All five new tests fail under it; all 70 existing ones pass.

- **Seven limit-attribution tests** (T7) and a `SlowTool` fixture. T7 asks for each limit to be
  proved *by removing the others*, which is the only useful question about limits that overlap:
  `assertWithinBudget()` checks four in a fixed order and the first to trip throws, so a test
  asserting only "it stopped with a `BudgetExceeded`" passes with the limit it names deleted.
  **The wall-clock limit turned out to have no test at all** — `Run::hasExceededDeadline()` had one
  call site in `src/` and none in `tests/`, and deleting the check left all 1,828 tests green. The
  test that reads like its coverage is about the agent-scope *token* budget; `RunState::TimedOut` is
  where every budget breach lands, so its name means "stopped by a limit" rather than "ran out of
  time". Reaching the limit needed a tool that moves the clock from inside `handle()`, the only place
  a test can act between two iterations of a run executing inline. Every new test sets every other
  limit generously and asserts the message of the limit under test.

- **A concurrency harness** — `tests/Support/RunsConcurrently.php`. Starts N real OS processes
  against one database and releases them from a barrier, so a test can assert what happens when
  workers genuinely collide. The barrier is the load-bearing part: application boot dwarfs the
  contended section, so without a rendezvous the processes run one after another and a concurrency
  test passes with the control deleted. `Queue/ConcurrentHarnessTest` asserts the harness's own
  overlap before anything relies on it. Deliberately not `pest --parallel`, which would collide with
  the shared-schema optimisation in `TestCase`.

- **`Performance/ConcurrentRunsTest`** (criterion 27) — twenty concurrent runs against one agent
  complete without starvation, lost steps or duplicated execution. It immediately established that
  `RunLock`'s database lease, which the class documents as "the authority", can be deleted with all
  22 serial lock tests green — including one named "grants ownership to one worker and refuses a
  second". Five simultaneous processes all acquire the same run.

- **Six workspace containment-layer tests** (T5). `LocalStorage::locate(mustExist: false)`
  re-resolves a write target that already exists, because a contained parent says nothing about what
  the leaf is a link to — and that re-check could be deleted with all 1,828 tests green. Two tests
  are named for exactly the case it protects. Both passed without it, because
  `WorkspaceFiles::write()` calls `storage->size()` for quota accounting first, and `size()` resolves
  with `mustExist: true`, so an escaping symlink is refused by a byte-count lookup several lines
  before the containment check written for it is reached. The new tests drive `LocalStorage`
  directly, which is the only way to reach the second layer with the first out of the way; three of
  them fail when the re-check is removed. A fourth pins the quota ordering in place deliberately, so
  that changing it is loud. The ablation also separated two controls the original tests read as one:
  a symlinked *directory* is caught by the parent check, a symlinked *leaf* only by the re-check.

- **Two session-isolation tests** (T3). `actor_type` could be dropped from `Session::isolationKeyFor()`
  with all 1,820 tests still green, while dropping `actor_id` beside it failed two — the existing
  "derives a different isolation key for every differing component" varies six of the seven components
  and never the actor's type. The collision is reachable: `ActorContext::system()` takes an arbitrary
  label as its id, so an automation labelled with a user's primary key shares that user's `id` and
  differs only in `type`, and without the type in the key they resolve to one session. Separately,
  `SessionResolver` folds the conversation into the origin so two conversations with the same agent
  and actor do not share a boundary — a comment that was the only thing asserting it, since the unit
  test passes `origin` ready-made and never exercises the resolver's composition. Both are now
  asserted, and each ablation fails exactly the test that names it.

### Fixed

- **A provider health write could fail a run.** `ProviderHealthMonitor::rowFor()` used
  `firstOrNew()` followed by `save()`, and `provider_key` is uniquely indexed. Two workers recording
  the first outcome for the same provider at the same instant both read nothing, both build a row,
  and the loser's INSERT was refused — with the exception coming out of the health write, out of the
  provider call, and failing the **run**. A provider that answered perfectly well, a run destroyed by
  its own bookkeeping. The window is narrow, since only the first write for a provider races and
  every later one is an UPDATE, but it is exactly the window a fresh deployment starts in: workers
  warm, health table empty. Now tolerates the duplicate and takes the row the other worker inserted.
  Hosts running a single worker were never affected.

### Documentation

- **T3's *Claimed by* column was incomplete.** `Summariser` scopes its read by `session_id`, and
  removing that filter leaves all four files T3 claimed green — it is `Context/SummarisationTest`
  that catches it. The control was real and tested; the plan did not know where.
- **Two configured abilities gate nothing.** `pandora.audit.view` is declared and read nowhere,
  because the audit page it was written for does not exist; `pandora.tools.manage` likewise, because
  the Tools page is read-only. Neither exposes anything — no audit record reaches any view and no tool
  can be altered from the UI — but an operator granting or withholding either sees no difference and
  cannot tell that from outside. Both are now named explicitly in a test rather than removed from the
  config, since deleting a published key would break a host that references it, and both belong in the
  v1.0 support statement.

- **`DelegationDecision` documented `$withheldTools` backwards.** It read "abilities the parent held
  and did not pass on", while `AbilityIntersection::withheld()` computes the other direction on
  purpose — what the child agent was configured for and was refused — and says so emphatically. The
  code was right; the parameter comment is now corrected.

- **T7's *Claimed by* column was wrong about the iteration limit.** Removing it leaves all five of
  the files T7 claimed green; what fails is `Feature/AgentRunTest`. The control was real and tested —
  the plan did not know where.

- **Recorded, not fixed: the agent token budget is enforced twice.** Deleting
  `assertWithinBudget()`'s token comparison leaves the suite green, because
  `BudgetGuard::limitsFor(Run)` reads the same `token_budget` column by another route. Defence in
  depth rather than a hole, and not equivalent for a delegated run, where `budgetOwner()` charges the
  agent at the root of the tree. Both layers are now asserted separately.

- **Recorded, not fixed: the provider health counters lose updates under concurrency.**
  `recordSuccess()` reads `consecutive_successes`, adds one and writes it back with no lock, so two
  concurrent successes both read N and both write N+1. It cannot fail a run and it feeds hysteresis —
  deciding whether a provider is degraded — rather than any security control. Making it exact means
  holding a row lock across a read-modify-write on the hot path of every provider call, which is a
  performance decision rather than a defect to quietly change inside an audit.

- **Recorded, not fixed: `Session::belongsToActor()` has no production call sites.** It is called only
  from a test, and its actorless guard is unreachable besides — `ActorContext` cannot produce a null
  `type`, so the comparison below the guard would already fail. Its docblock states a rule about
  system sessions that a reader would reasonably take for an enforced one, and it is not enforced
  anywhere.


## v0.1.3 — 2026-08-19

**This release carries two security fixes.** Untrusted content could close its own delimiter and
continue outside it in a `system` message — a memory is the one that matters, because it persists —
and `read_config` could publish an allowlisted credential-shaped key into a tool result. Both are
detailed below. Hosts should upgrade; no host action is required beyond doing so.

Phase 9's threat audit continues. First T1, T4, T10 and T11, chosen because all four sit where a
fake stands in for a real boundary; then T12 and T14, chosen because a concurrency test that never
actually contends passes trivially and nothing about reading it says so; then T2, expected to be the
dull one. T10 and most of T12 audited clean, which is a result rather than an absence of one.

The T12/T14 findings are all in the **suite** rather than in shipped behaviour — no security fix was
needed — and the root cause of four of the five is that the suite runs serially, so every row lock in
the codebase was untestable and therefore untested.

T2's are the same: no shipped behaviour was wrong, and both findings are about what the suite could
not see. Tenancy has more tests than any other threat in the model and all three of its controls held
under removal — but nothing checked that any given *model* had opted into the scope, and nothing
checked that a queued job re-enters the tenant it carries. The second one shares a root cause with
T12/T14: jobs run inline under `QUEUE_CONNECTION=sync`, so the dispatching process hands a job the
context a real worker would have had to re-establish for itself.

### Security

- **Untrusted content could close its own delimiter.** `<file>`, `<memory>` and `<environment>`
  interpolated their content straight between the markers, so a document, a remembered note or an
  agent's name containing `</file>` — or `</memory>`, or `</environment>` — closed the region and
  continued *outside* it, in a **system** message. A delimiter the content can write is not a
  delimiter.

  Memory is the one that matters, because it persists. A memory is written by the `remember` tool,
  which is driven by model output, which may be reading an attacker's page: store one crafted note
  and every later run in that scope carried it, in the instruction region, past a marker it had
  closed. `UntrustedBlock` now neutralises every closing marker for its own tag, case- and
  whitespace-insensitively, and neutralises rather than strips, so a style guide containing
  `</file>` in a code sample still reads correctly.

  **Behaviour change:** attached context files and retrieved memories now reach the model as `user`
  messages rather than `system` ones. Both are UNTRUSTED in the trust boundary — the same line as a
  web page and a channel message — and every other untrusted string in the system is already kept
  out of the instruction position. No host action is needed; if you depend on the exact prompt
  layout, the section order is unchanged.
- **`read_config` refuses credential-shaped keys even when allowlisted.** The allowlist is exact-match
  and never a prefix, which was already the right design, but an exact allowlist is still a person's
  judgement and `services.stripe.secret` is a key somebody could reasonably add while wiring up a
  tool. One config line and a live credential became a tool result, read by a model and stored in an
  execution row the redactor would not clean, because the key it is filed under is `value`. Refused
  on the key, before the value is read. The refusal names the config entry to remove.

  The denylist is a **hard-coded baseline plus whatever the deployment adds**, not the redaction
  list alone. `pandora.security.redact_keys` is tuned for output noise — an operator dropping
  `session` because it clutters every trace is making a reasonable call about logs — and deriving
  the refusal from it meant a change made for one purpose silently weakened another. Narrowing
  `redact_keys` now narrows redaction and cannot touch this.

### Fixed

- **`pandora:tool:list` no longer prints `required` for tools that need no approval.**
  `RiskLevel::requiresApprovalByDefault()` hard-coded `high || critical` while the gatekeeper reads
  `pandora.approvals.required_for`. Both agreed on the shipped defaults, so a deployment that
  narrowed the floor to `critical` got a console table saying a high-risk tool required a human when
  it did not. Found by deleting a mitigation and watching nothing fail — the method was never on the
  enforcement path.

### Changed

- **The MySQL leg of the matrix runs in a fraction of the time.** It took 604 seconds against
  MariaDB's 232 on identical tests, and the cause was the test harness meeting MySQL 8's DDL path.
  With no wrapping transaction available — Pandora catches unique-key violations as normal control
  flow, and on PostgreSQL a failed statement poisons the enclosing transaction — the harness empties
  every table between tests: ~35 tables times ~1,830 tests, or roughly 64,000 statements per run.

  `TRUNCATE` is DDL. InnoDB drops and recreates the tablespace, MySQL 8 routes that through its
  transactional data dictionary, and it fsyncs, because MySQL 8 ships the binary log **on** where
  MariaDB ships it off (verified: `mysql:8.4` reports `log_bin=1`, `mariadb:11` reports `0`). The
  cleanup is now `DELETE`, which is ordinary DML — no tablespace churn, no dictionary write, no
  implicit commit — and it is faster on every engine rather than only the slow one.

  Measured on a real MySQL 8.4: the same 260 tests went from **395.77s to 31.34s**.

  `DELETE` does not reset `AUTO_INCREMENT`, and nothing here depends on that — Pandora's keys are
  ULIDs, and no test asserts an id value against the two auto-increment tables in play.
- **The table listing is cached for the life of the process.** `Schema::getTables()` ran once per
  test, which on MySQL 8 is a data-dictionary query, to answer a question whose answer changes only
  when the migrations do. Invalidated in the one place the schema is rebuilt.

### Added

- **`Security/ExactlyOnceUnderLockTest`** (T14) — the two row locks that carry "exactly once", which
  nothing had ever exercised. Deleting `lockForUpdate()` from `ApprovalManager::resolve()` left all
  1,809 tests green, and deleting it from `ExecuteToolCall::fanIn()` did too: a lock does nothing in
  a serial test and cannot fail one. The new tests open a second connection to the same database and
  hold a real row lock on it. They **skip on SQLite**, where `lockForUpdate()` compiles to nothing
  because SQLite has no row locking, and run on the four server-engine legs of the matrix.
- **Two idempotency tests that now dispatch what a queue would dispatch** (T14). The retry cases sent
  `ExecuteToolCall` without the tenant and actor a real at-least-once redelivery carries, so the
  actor came back null and the tool's own `authorize()` refused the second call — they were proving
  that a job stripped of its actor is denied. Every guard in `ExecuteToolCall` could be deleted and
  they stayed green; dispatched faithfully, the same removal refunds the customer twice. A further
  case redelivers while the run is still waiting on another call, which is the only scenario where
  the execution-row guard stands alone rather than being covered by the terminal-run check beside it.
- **A test for the stale Approve button on a cancelled run** (T14). `ResumeApprovedRun` refuses to
  act on a terminal run, and nothing reached that check.
- **Two tests for what counts as a replay** (T12). Replay protection is a unique INSERT, so both
  `WebhookReceiver` and `AutomationDispatcher` catch a constraint violation as a normal outcome, and
  `DetectsUniqueViolations` keeps that catch narrow. Widening either to every `QueryException` left
  all 28 webhook and idempotency tests green — they all reach a healthy database — while in
  production it would answer *this webhook was already processed* to a delivery that was in fact
  dropped. The insert now fails for a reason that is not uniqueness, and the fault has to come back
  out as a fault.
- **`Security/TenantScopeCoverageTest`** (T2) — the tenant scope's *opt-in*, which was a convention
  rather than a control. Removing `use BelongsToTenant;` from each of the 26 models that carry it,
  one at a time, found six that left the whole suite green: `Approval`, `AuditLog`, `Observation`,
  `WebhookDelivery`, `ChannelDelivery` and `ChannelLinkCode` — the first two being the record of who
  authorised a destructive tool call and the record that it happened. It hid because the write side
  never depended on the trait (`ApprovalManager::request()` and `AuditLogger::record()` set
  `tenant_id` explicitly) and because no test ever performed a cross-tenant *read* of those models —
  a deleted scope is invisible to a same-tenant read. The new test asks the migrated schema which
  tables carry a `tenant_id` column and requires the trait on every model mapping to one, so the
  model this is really about — the one added next month — cannot omit it. `ProviderCredential` is the
  single exemption, pinned by a test of its own.
- **`Security/QueuedJobTenancyTest`** (T2) — the tenant a queued job carries.
  `ResolvesPandoraContext` re-enters it, with a docblock naming the stake: "Forgetting this is the
  classic way a queued job silently reads across every tenant." Removing the re-entry left all 1,818
  tests passing, twice — once by nulling the carried tenant, once by dropping the wrapper so the job
  inherits the worker's context. Under `sync` the ambient tenant stands in for the carried one; and
  losing a tenant does not make a read fail, it makes it *wider*, so the job finds its run and
  succeeds and every "it worked" assertion passes. The new tests dispatch from outside any tenant,
  the way a worker actually starts, and assert the leak: an audit row must carry the tenant the job
  was handed, and a job given another tenant's run id must leave that run in `queued`.
- **Two tests naming `Approval` and `AuditLog` in `TenantIsolationTest`** (T2). The two objects with
  real authority deserve an assertion a reader can find by name; the approval case asserts
  unreachability *by id* through `ApprovalManager::approve()`, not merely absence from a list.
- **`Security/UntrustedContextTest`, `InjectionToDestructiveCallTest`,
  `ApprovalArgumentFidelityTest`, `ApprovalFloorAgreementTest`** (T1). The end-to-end one is the
  sentence the threat model actually makes and nothing had ever exercised: a model reads a poisoned
  document and then demands a refund, in one run, through the real loop. The fake provider obeys the
  injection completely, on purpose — the mitigation has to be the layers, not the model's judgement.
- **`Security/CredentialExtractionTest`** (T4) — the extraction clause, which had no test.
- **A broadcast test that checks what its name claims** (T11). `BroadcastTest` had one called
  "versions and redacts every broadcast payload" that asserted nothing about redaction and passed
  with the redactor deleted from the base class. Renamed to what it does, with the promised
  assertion added beside it.


## v0.1.2 — 2026-08-17

Phase 9's threat audit begins. Four of the fifteen threats now have tests that were checked by
removing the mitigation and watching them go red — and the first four found one live vulnerability,
one criterion that described behaviour the package does not have, and one rule that had never been
enforced anywhere.

### Security

- **The MCP HTTP client no longer follows redirects (SSRF).** Guzzle follows them by default, so a
  hostile or compromised MCP server could answer `302 Location:
  http://169.254.169.254/latest/meta-data/` and have Pandora re-send its POST to the cloud metadata
  endpoint — across an HTTPS-to-HTTP downgrade, into the link-local range — then return the response
  body to the model as tool output. An MCP endpoint is operator-configured precisely so that nothing
  on the far side chooses where this application connects; a `Location` header was a way around
  that. Redirects are now disabled at the client and a 3xx is refused with a new `redirected` reason
  rather than reported as `server_unavailable`, which would have read to an operator as an outage.

  **No action needed on upgrade.** A legitimate MCP server does not redirect its JSON-RPC endpoint;
  if one in your deployment does, point `endpoint` at the final URL. The refusal names the location
  it declined to follow.

  Hidden until now because every MCP test binds `FakeMcpServer` in place of the HTTP transport — a
  fake that never had a URL cannot lose one. `Mcp/TransportUrlOriginTest` drives the real transport
  against `Http::fake()` and asserts the URL requested, not merely the answer received.

### Added

- **`Architecture/NoOutboundHttpFromToolsTest` (T6a).** No core tool makes an outbound request, and
  now nothing can add one quietly: the source, the stream wrappers and the constructor wiring of
  every shipped tool are all checked. The threat model's SSRF allowlist is documented as a
  *specification for a tool that does not exist* rather than a control that is running, and this test
  is what goes red on the day it needs to be built.
- **`Skills/UntrustedSkillTest` (T9).** A hostile skill body — install instructions, a shell command,
  an embedded tool call, a prompt-injection payload — is stored verbatim, lands disabled, grants
  nothing by declaring `required_tools`, and executes nowhere.
- **`Architecture/ModuleBoundaryTest` asserts T15 over every model.** No `$guarded = []`, an explicit
  `$fillable` on all twenty-nine, and no `unserialize()` anywhere in `src/`.

### Fixed

- **ADR-0008's last consequence was wrong, and is amended.** It said skill instructions still reach
  the prompt. Nothing in `src/` reads them: a skill can be imported, attached to an agent and shown
  on its detail page, and its text reaches no prompt because nothing composes it into one. Skills are
  inert, not merely unprivileged. The test asserts the current state, so wiring them into context
  turns it red and the untrusted-content handling gets built at the same time rather than assumed.


## v0.1.1 — 2026-08-12

Installing v0.1.0 from Packagist into a fresh Laravel application — which nobody had done, because
every test in the suite runs against the source tree through Testbench — found the package's most
visual feature silently absent on a stock install.

### Fixed

- **`pandora:status` no longer calls the control center "enabled" when it cannot run.**
  `pandora.ui.enabled` says the control center is *wanted*; Livewire says it can *exist*. The service
  provider returns early and registers no `/pandora` route at all when the class is missing, but the
  status line read only the config flag. Following the documented path on a stock install therefore
  produced a 404 on the thing the README leads with. Three states now — `headless`, `unavailable`,
  `enabled`.
- **`pandora:install` names Livewire as its own step**, instead of closing with "Then open /pandora"
  and never mentioning it.
- **The README says plainly that the bare install is headless**, and what to add for the UI.

### Changed

- **CI retries `composer update` three times.** A single `curl error 60` fetching one zipball turned
  the whole matrix red with nothing wrong in the package. Cosmetic before; not any more, now that a
  green matrix is a required check on a branch where merging publishes.
- **The matrix reports through one check, `tests complete`.** A branch ruleset names the checks it
  requires and a matrix expands into one check per leg, so requiring them individually means editing
  the ruleset every time a database is added — and a leg added but not required is a leg nobody has
  to pass. It uses an explicit result check rather than bare `needs:`, because a skipped or cancelled
  job does not fail its dependents.

### Documentation

- `docs/development/fake-boundaries.md` gains a sixth entry: **the suite's own dependencies.**
  `livewire/livewire` is a dev dependency, so `class_exists()` is true for every test that will ever
  run and the code handling its absence is unreachable by construction — untestable by layout rather
  than untested by oversight. It is the same lesson as the two Phase 6 defects, in a place nobody had
  thought to look, and it was only findable by installing the published package.


## v0.1.0 — 2026-08-12

The first published release. Nine phases of work: a durable agent kernel, tools with approvals,
memory, automations, delegation, an MCP client and server, workspaces on object storage, channels
with a Slack reference extension, and a Livewire control center — 1,756 tests, PHPStan level 8 with
no baseline, Pint clean.

**It is `0.x` deliberately.** The public API is usable and in use; it is not yet promised. Phase 9 —
which proves every T1–T15 threat by removing its mitigation and watching the test fail — stands at
3 of 34 criteria. `docs/product/support-statement.md` names what is supported, what is excluded by
design, and what ships **known untested**. Read it before depending on this in production.

Everything below this heading is the development history that produced it, kept by phase.

### Known untested at 0.1.0

- **Two channel identities interleaving on one account in real time** (Phase 8 §5). The sequential
  case is driven against a real Slack workspace and holds; the concurrent one needed a second Slack
  account that did not exist. A defect here would be a race in session resolution, not a wrong
  isolation key.
- **T1–T15 are not yet proved by mitigation-removal.** Each threat names passing tests, and those
  tests have not all been audited against the bar Phase 9 sets for them.
- **Retrieval quality with the default embedding provider.** `HashEmbeddingProvider` is lexical, not
  semantic; the vector path is real, the semantics are not. Configure a real provider for recall.

See `docs/development/fake-boundaries.md` for the full inventory of what the test suite's fakes
structurally cannot prove.


## Phase 9 — Hardening, first pass

### Fixed

- **The MCP namespace separator falls back to `-`, not `.`.** The configured default was already `-`
  after the Phase 6 fix, but `Namespacing::separator()` fell back to `.` whenever the config value was
  an empty string or not a string — so an operator's typo silently reintroduced the exact Phase 6
  failure: every remote tool rejected by the provider with `400 Invalid 'tools[0].function.name'`, in
  a message naming neither MCP nor the tool. A fallback is a default nobody chose, so it is now held
  to the same grammar as the one they did. Found by writing the test for it, not by hitting it.

### Added

- **`Providers/FunctionNameGrammarTest`** — every tool name, and every composed remote name, is legal
  in OpenAI's and Anthropic's shared function-name grammar (`^[a-zA-Z0-9_-]{1,64}$`). Asserted against
  the names directly, sending nothing anywhere, because `FakeProvider` accepts any name a tool cares
  to have and a fake that enforced a vendor's grammar would be a vendor.
- **`Tools/ArgumentSurvivalTest`** — every property a tool advertises is a property it validates,
  unless it has explicitly declared that it carries undeclared arguments, which exactly one class in
  the system may do. Reverting the Phase 6 fix fails two of its four tests.
- **`Security/HostResolverTenancyTest`** — tenancy driven through a bound host resolver rather than
  `TenantManager::with()`. Every other tenancy test in the suite used the override path a queued job
  uses, so `NullTenantResolver::current()` was the only resolver that had ever run, and a green suite
  could not distinguish *Pandora asked and got null* from *Pandora never asked*. Closes the last
  unticked section of the Phase 7 walkthrough without needing a two-tenant host.
- **`docs/development/fake-boundaries.md`** — every fake that stands where a real system would, what
  it structurally cannot prove, and what closes the gap or that the gap is accepted. Six entries.
  Three were closed only after a defect or a walkthrough pointed at them, which is the pattern the
  inventory exists to break.

### The matrix is green again, and it cost two real bugs to get there

It had not run since channels landed. Restoring it found both of the defects below, neither of which
SQLite can express — it does not enforce a declared column width, so the two engines that do were the
only ones that could have said so.

- **A skill's slug was derived from the *unbounded* server-supplied name** and stored in a
  `varchar(191)`. The name was truncated on the way in; the slug was not, so it inherited the full
  length. All four real engines rejected it, which means a remote MCP server could stop skill
  discovery for everything behind it by choosing a long name. Truncating alone would have been worse
  in one way — two names sharing a prefix would collapse onto one slug and `updateOrCreate` would
  overwrite one with the other, letting a server retire a skill by naming a new one after it — so a
  truncated slug now carries a digest of the full one.
- **`pandora.mcp.client.max_description_length` is a dial pointed at a ceiling nobody wrote down.**
  `description` is a `text` column: 65,535 **bytes** on MySQL and MariaDB, unbounded on PostgreSQL,
  unenforced on SQLite. The config now says so.
- **The object-storage leg pinned `bitnami/minio`**, whose Docker Hub catalogue was retired, so the
  tag stopped resolving and the job died before PHP was installed. MinIO now starts as a step against
  the official image and owes nothing to a vendor's distribution policy.


## Phase 6 — MCP walkthrough fixes

Driving the MCP half of `phase-6-walkthrough.md` against real servers found that the MCP **client**
had never worked outside the test suite. Two of the entries below are that.

### Fixed

- **The remote tool namespace separator is now `-` (was `.`).** OpenAI and Anthropic both hold
  function names to `^[a-zA-Z0-9_-]+$`, so every approved remote tool made the provider answer
  `400 Invalid 'tools[0].function.name'` and the run failed with a message naming neither MCP nor
  the tool. The separator has to be reserved *and* legal in a provider's grammar; `-` is both and
  `_` is not, because core tool names are full of underscores.

  **Upgrading:** every `namespaced_name` changes, and the namespaced name is part of the schema
  hash — so the next discovery reports every remote tool as changed and revokes its approvals. That
  is correct (an approval names a specific string) and it means re-approving everything once.
- **Remote tool arguments reached the far end.** `RemoteTool` declares only `arguments` in its
  rules, and Laravel's validator returns only the keys it has rules for — but a model forms its call
  against the schema the *server* advertised, so its arguments are top-level and were stripped
  before `handle()` saw them. Every remote call arrived as `{"arguments":{}}`, succeeded, and was
  audited as allowed. `Tool::carriesUndeclaredArguments()` is false for every tool in core and true
  only for `RemoteTool`, whose arguments were never ours to declare.
- **The MCP page names the agent an approval belongs to**, instead of printing its ULID. Falls back
  to the key when an approval outlives its agent, which is a real state and still needs revoking.

### Added

- **`pandora_mcp_tools.previous_description`**, and a before/after on the MCP page. Two hashes say
  *that* a tool moved; only this says *what* moved, which is the whole question when the thing that
  moved is a sentence written by a stranger and read by a model. The page now distinguishes "its
  description changed" from "its description is unchanged, so what moved is a parameter".
- **Providers collapse to one row each.** Every connection used to render its
  whole model catalogue whether or not anybody was reading it. The closed row
  carries the scanning answer — health, credential, model count — and a
  connection that is not answering, holds no credential, or is charging against
  stale pricing opens itself and says which, because a closed row is a claim
  that nothing there needs you.
- **Approve from the MCP page**, gated on `mcp.manage` like Revoke. The page existed to make a
  change reviewable and then offered no way to act on the review. The hash is re-derived server-side
  rather than carried through the browser.

### Changed

- **The test suite no longer shadows its own configuration.** `pandora:install`
  publishes the config as well as the migrations, and `InstallationTest` runs it
  sixteen times while cleaning up only the migrations — so every full run left a
  published `config/pandora.php` in the Testbench skeleton and the next run
  silently used that snapshot instead of the package's. Nothing failed;
  `mergeConfigFrom()` merges one level deep, so a key added to the package
  quietly did not exist.
- **Paginated pages use Pandora's own paginator.** Laravel's default view is
  written for Tailwind, which this package does not ship, so `/runs` and
  `/approvals` rendered both of its blocks at once and its inline chevrons —
  sized entirely by Tailwind utilities — filled the page.
- `pandora.mcp.server.middleware` documents that it **must authenticate**. The bare `api` group in a
  stock Laravel application authenticates nobody, so `tools/list` works, every `tools/call` is
  refused, and `mcp.exposure_denied` records `reason: no actor` — which reads as a broken server and
  is an unconfigured one.


## Phase 8 — Channels and extensions (in progress)

### Added

- **A `Channel` contract, and an inbound pipeline that refuses strangers.** A message from a channel
  identity nobody has linked creates no run, no session, no conversation and no actor. It is
  recorded, audited at `warning`, and answered once with instructions. There is no guest seat: a
  session is history, cost and context, so an anonymous one is either shared between strangers (T3)
  or minted per stranger.
- **Identity linking with evidence from both sides** (ADR-0015). A short-lived, single-use code is
  issued *into the channel* — proving control of the channel account — and redeemed *inside an
  authenticated host session*, proving control of the host account. Codes are hashed at rest and
  rate-limited per identity and per redeemer. `LinkCodes::redeem()` takes the user from the guard and
  has no parameter that could name anybody else.
- **A link epoch inside the session isolation key.** Re-linking is a new boundary, never a
  restoration: a reassigned Slack handle cannot walk into the previous holder's transcript.
- **`pandora_channel_accounts`, `_identities`, `_link_codes`, `_deliveries`.** The account fixes the
  tenant and nothing in an inbound payload can change it. The unique index on
  `(account, direction, external_message_id)` makes a platform retry produce one run.
- **An undeliverable reply is a recorded failure, never re-routed.** Visible on the run and on the
  Channels page, and never sent to another channel or address — "at least it got through" is not a
  security property.
- **Approvals are announced to a channel and never resolved from one.** Replying "yes" in Slack does
  nothing, deliberately: an approval is a human authorizing a specific call with the real arguments
  in front of them.
- **`Pandora\Testing\FakeChannel`**, a first-class deliverable rather than a fixture: it delivers,
  fails, throws, and builds inbound messages including retries of one already sent.
- **Extension manifests as inert data** (ADR-0016). An `extra.pandora` block, read from Composer's
  own `installed.json` — no autoloading, no `class_exists`, no service provider — so the control
  center can describe a package that has never been booted, including one that would fatal if it
  were. A manifest describes and never grants: declared-but-unregistered simply does not exist, and
  registered-but-undeclared is shown to a person rather than blocked.
- **No marketplace, no remote install, no update check.** Excluded rather than deferred, and a
  structural test fails if a route, a command or a network call ever appears on that surface.
- **The Channels page, the Extensions page, and the agent's Channels tab** — the last replacing its
  Phase 3.5 stub. The Channels page can unlink and cannot link: an operator's belief about who owns a
  remote handle is not evidence, and a control acting on it would make an admin screen an
  authentication mechanism.
- **`pandora:channel:list` and `pandora:extension:list`.** Both read; neither has a sibling that
  writes.
- **`michal78/laravel-pandora-slack`** — the reference extension, in its own repository, depending on
  core through Composer. It needed no core change at all, and its own suite runs against real core.

### Changed

- `PendingAgentRun::viaChannel()` puts the channel and the participant into the session isolation
  key, so two people in one Slack channel are two sessions.
- The agent detail page gains a live **Channels** tab; the Phase 3.5 stub for it is gone.

### Fixed

- A published `config/pandora.php` left in the Testbench skeleton by a Phase 7 `vendor:publish` was
  shadowing the package config in the suite. `mergeConfigFrom()` merges one level deep, so its
  `features` and `abilities` arrays replaced the package's outright.


## Phase 7 — Workspaces on object storage (in progress)

### Added

- **Workspaces and context files on S3-compatible object storage** — AWS, DigitalOcean, Hetzner,
  MinIO, R2. `Workspace::disk` decides, and it is read for the first time since Phase 5 created it.
- **A storage contract with two adapters**, whose containment logic is deliberately *not* shared
  (ADR-0013). The filesystem keeps resolve-with-`realpath`-then-check; object storage normalises
  keys lexically, because it has no links to follow and no second key for the same bytes.
- **Context files behind an ETag cache with ranged reads.** They are read on every iteration of
  every run, so the naive version is a full GET per file per iteration. A root may now be written
  `disk:<name>/<prefix>`, and roots vouch only for their own kind.
- A **MinIO leg in CI**, mandatory for the same reason the pgvector leg is.
- **Workspace creation, editing and removal in the control center**, with no path field anywhere in
  it. `pandora.workspaces.roots` declares where workspaces may live — a disk and a base prefix, by
  key — and the path is composed as `<base>/<tenant>/<slug>`. A request names a key or it names
  nothing; an empty root list permits nothing rather than everything.
- **`list_files`, `read_file` and `write_file`** — the workspace tools an agent uses, over
  `WorkspaceFiles`, so containment, quota and detected-MIME matching are inherited rather than
  restated. Every refusal reaches the agent as an ordinary tool failure and the run continues.
  `read_file` is bounded and reports truncation; `write_file` is `medium` risk, so an `observe_only`
  agent may look and not write.
- **Attaching a workspace to an agent from its Workspace tab**, tenant-scoped and audited. It was
  previously writable only from code.
- **Operator uploads** from the Workspaces page, into the directory being browsed. Written through
  `WorkspaceFiles::write`, so the quota, the detected-MIME allowlist and containment apply exactly
  as they do to an agent's write; `pandora.workspaces.max_upload_bytes` bounds one request. Recorded
  as `workspace.file_uploaded` alongside the write's own entry, because "an agent wrote this" and
  "a person put this here" are different facts.
- **Streamed, audited downloads.** `/pandora/workspaces/{workspace}/download?path=…` sends the bytes
  through the application, chunk by chunk, and writes a `workspace.file_downloaded` audit entry.
- `pandora.features.workspaces` **defaults to on**, which un-defers the Workspaces page and the
  agent's **Workspace** tab.

### Changed

- A workspace's `disk` and `root_path` are **immutable after creation**. Everything else — name,
  description, quota, MIME allowlist — is editable. Re-pointing a root orphans every path already
  written and, on object storage, moves not one byte.
- Deleting a workspace removes the row and detaches its agents; **the files are left where they
  are**, and the audit entry records `files_removed: false`. A bulk delete is N calls with no
  transaction, and a partial failure leaves a half-emptied prefix under a row claiming it is gone.

### Security

- An unreachable disk is a **refusal, never a fallback** to local storage. A file written to a
  fallback lives on exactly one container while every other node reads past it, and nothing about
  that looks like an error.
- `Content-Type` on an object is never consulted. It is chosen by whoever uploaded, exactly like a
  file extension, and it looks more authoritative — MIME still comes from the magic bytes.
- Pandora stores **no object-storage credential**. A workspace names a disk the host configured.
- **No presigned URL is issued for any workspace**, and a test greps `src/` to keep it that way. A
  signed object URL is a bearer token until it expires — forwardable, logged by every proxy it
  crosses, and invisible to the audit trail the moment it is issued.
- The feature flag is checked in **every mutating action and in the download**, not only when the
  page renders. A page is where a flag gets honoured and a forged request is the one that never
  renders one.
- **No workspace tool takes a workspace argument.** The workspace comes from the agent, which holds
  at most one, so "first, write this to the finance workspace" in a document the agent is reading
  has nowhere to land — the same shape `recall` uses against the same attack.
- A download's `Content-Type` is always `application/octet-stream` with `nosniff` and a sanitised
  filename. The store's own type and the extension are both chosen by whoever wrote the file, and
  in a workspace that is a model.

## Phase 6 — Delegation and MCP (unreleased)

### Added

- **An MCP client**: servers, transports, discovery, per-agent approval, namespacing and health.
  Remote tools reach a run as ordinary tools — same validation, same policy, same execution row,
  same redaction.
- **Approval is per agent, per tool, and of a HASH** covering the remote name, the namespaced name,
  the **description** and the input schema. A server that rewrites any of them has un-approved
  itself: the approval is cleared, `mcp.schema_changed` is recorded at `warning`, and the tool fails
  closed until a human approves the new version.
- **A Pandora MCP server**, off by default, exposing only what an allowlist names and authorizing
  every call against the actor behind the token.
- **Skill discovery from MCP** — instructions only, disabled, attached to nobody (ADR-0008).
- `pandora:mcp:list`, `pandora:mcp:discover` and `pandora:mcp:approve`; the MCP page; the agent's
  **Permissions** tab.
- **`FakeMcpServer`** in `src/Testing` — a remote server that hangs, disappears, returns oversized
  bodies and rewrites its descriptions. A deliverable, not a fixture.

### Security

- **Discovery approves nothing**, for anybody, ever. There is no trusted-server flag and no
  auto-approve key: anything that both discovers and enables is a remote-controlled permission grant.
- **A remote tool can never resolve where a core tool is expected.** The namespace separator is
  reserved at registration, and resolution is split by origin rather than by comparing strings.
- **`stdio` is refused unless explicitly enabled** — it executes a local binary named by a database
  row. The command is passed as an argument list, never through a shell.
- Remote descriptions are bounded, escaped where rendered, marked as foreign, and never placed in an
  instruction position.
- A remote failure — hang, outage, oversized body, protocol error — is an ordinary tool error. The
  model is told less than the operator.
- Pandora stores **no MCP credential**: a server row names a key in the existing encrypted store.

### Fixed

- **A run with no conversation could not see its own tool loop**, so it repeated
  one call until its iteration budget ended it. Every delegated child is
  conversation-less by design, as is every autonomous trigger — schedule,
  webhook, event, console. `RunToolLoopProvider` reconstructs the loop from the
  tool execution rows for exactly those runs; a chat run is unaffected.
- **A refused call said nothing an operator could read.** A late denial kept the
  decision the row was created with, a tool that returns a failure rather than
  throwing wrote no `error_message`, and a child ending badly closed its
  parent's call with an empty error. All three now record the reason that
  applied.
- A model told `No result.` about a call refused before it ran learns nothing
  and calls again: `ToolExecution::modelContent()` now falls back to
  `decision_reason`.

### Upgrading

- **If you published `config/pandora.php` before this release**, your provider
  list predates `RunToolLoopProvider`. The package appends it when your list
  omits it, so nothing breaks and no action is required — but adding it
  explicitly keeps the file honest about what runs.

## Phase 5 — Memory and context (unreleased)

An agent that remembers is an agent that will repeat something, so the security
question changes from "may this actor do this?" to "whose was this, and who is
standing here now?" — asked at retrieval, about a fact written by someone no
longer in the room.

### Added

- **`MemoryItem`** with six scopes (global, tenant, user, agent, conversation,
  workspace), six types, provenance, confidence, sensitivity and expiry.
- **Scoped retrieval.** Scope is derived from the run's session and can never be
  named by a tool argument. The `recall` tool has one parameter and it is the
  search text.
- **Lexical retrieval needing no vector database** — portable across SQLite,
  MySQL, MariaDB and PostgreSQL with nothing installed. This is the shipped
  path, not a fallback.
- **`EmbeddingProvider` and `VectorStore` contracts**, a portable brute-force
  store, and a **pgvector adapter** with its own mandatory CI leg. A store is an
  accelerator, never an authority: everything it proposes is re-filtered by
  scope before it is returned, and an unreachable store degrades to lexical and
  records the degradation.
- **Curation.** Credentials are never stored in any status; every claim about a
  person waits for a human. Forgetting hard-deletes the vector and soft-deletes
  the row. Expiry is a retrieval predicate first and a sweep second.
- **`remember` and `recall` tools**, and `pandora:memory:sweep` / `:forget` /
  `:export`.
- **Context pipeline**: `AttributeAllowlist` (no `toArray()` path to a prompt),
  context files resolved against configured roots only, conversation
  summarisation as a stored artefact, and redaction inside `ContextBuilder`.
- **Workspaces** with path containment checked after resolution on every
  operation, quotas claimed by conditional increment, and MIME matched on the
  detected type rather than the extension — **built, and deferred to Phase 7
  behind `pandora.features.workspaces` (off).** The code and its tests stay in
  the tree; what is withheld is the way in, from everybody, including an
  operator holding every ability. Deferred because creating a workspace means
  choosing a root, and a UI field that accepts a root path accepts `/`.
- **Memory page**, and the agent's Skills and Memory tabs. The Workspaces page
  and the agent's Workspace tab say the feature is coming.

### Fixed

- A global memory written inside a tenant became permanently invisible:
  `BelongsToTenant` stamps `tenant_id` on `creating` and the guard ran on
  `saving`, one hook too early.
- PostgreSQL retrieval silently missed everything written with a capital
  letter — its `LIKE` is case-sensitive and the other three engines' are not.
- A write through a symlink escaped the workspace root, because resolving a
  path for creation checked only the parent directory.

### Changed

- **`pandora:install` runs the migrations when it is not interactive.**
  `--no-interaction` means "take the default answers", and the default answer is
  yes; it used to print "not run (non-interactive)" and exit 0 with no schema,
  leaving a scripted install no error to detect. `--no-migrate` is still the way
  to opt out, and the command now verifies the schema exists afterwards rather
  than reporting success on the strength of having called `migrate`.
- **Migrations publish under a current timestamp** via `publishesMigrations()`,
  following the application's `database.migrations.update_date_on_publish`
  setting. The packaged files are named `0001_01_01_*` so they sort among
  themselves; a host that took those names verbatim could not order its own
  migrations relative to Pandora's.
- **`pandora:agent:list` reports a run count per agent**, so the Agents page can
  be cross-checked against it.

### Security

- **The Memory page disclosed every user's memories to every user.** Reading it
  required only `pandora.access` — the ability an authenticated user holds by
  default — and the listing is filtered by memory scope and status, never by
  viewer. Reading now requires `pandora.memory.manage`, the same ability
  approving and forgetting already required, and the sidebar entry is filtered on
  it too. Found by the Phase 5 host walkthrough. Hosts that granted
  `pandora.access` broadly and `pandora.memory.manage` narrowly were affected;
  no configuration change is needed to take the fix.

## [Unreleased]

### Added
- **Phase 0 — Discovery and architecture.** Product vision, feature-parity matrix (69 capabilities
  classified against OpenClaw and Hermes Agent), terminology, architecture overview with three
  evaluated approaches, security model with a 15-item threat model, execution model, provider model,
  database model, realtime model, 13 ADRs, phased roadmap, and the Phase 1 acceptance plan.
- Package skeleton: `composer.json`, module directory structure, CI workflows, tooling configuration.

- **Phase 1 — Kernel vertical slice.** A complete path from a chat message to a streamed, traced,
  cancellable, audited agent run:
  - Service provider with headless and control-center installation modes; `config/pandora.php`;
    `Pandora` facade; tenancy and actor abstractions with zero-config single-tenant defaults.
  - Nine migrations with ULID keys, nullable tenant scoping and cross-engine-portable schema.
  - `Agent` model, `AgentDefinition` classes with `AgentBlueprint`, registry with class↔database sync
    where class definitions win for the fields they set.
  - Durable run state machine (13 states), append-only run traces, dual cache+database run locking,
    budget enforcement, cooperative cancellation with child propagation.
  - `StartAgentRun` / `ContinueAgentRun` queued jobs; `RunFailer` so a poison job still reaches a
    correct terminal state.
  - Provider contracts and DTOs; `FakeProvider` for tests; `OpenAiCompatibleProvider` with SSE
    streaming, tool-call reassembly and full error classification.
  - Context pipeline with token budgeting and recorded omissions; three context providers.
  - Redacting, versioned Reverb broadcast events with delta coalescing; fail-closed channel
    authorization; correct polling fallback when Reverb is disabled.
  - Livewire control center: chat, dashboard, runs index, run trace — with a self-contained
    light/dark design system and no build step.
  - `pandora:install` (idempotent), `pandora:status`, `pandora:agent:list`, `pandora:agent:run`.
  - Append-only audit log with correlation IDs.

- **Visual identity.** The Pandora brand applied across the control center:
  - Brand assets shipped in `resources/dist` — full and compact lockups in light and dark, sidebar
    lockup, standalone and monochrome icons, raster app icons, favicons and the web manifest.
    Publishable with `--tag=pandora-assets`, and served from the package by a route when they are
    not published, so a fresh install is never a broken-looking one.
  - The brand kit's `design-tokens/pandora.css` is the source of truth for colour, radius and
    shadow; every `--pd-*` token in the control center derives from a `--pandora-*` token.
  - Reusable Blade components: `x-pandora::brand`, `icon`, `button`, `card`, `badge`, `status`,
    `empty-state`.
  - Theme and sidebar state resolve in `<head>` before the first paint, and light/dark artwork is
    switched by CSS, so neither the surfaces nor the logo flash the wrong variant.
  - Favicons and app icons in the layout; sidebar lockup when expanded, standalone icon when
    collapsed; a branded access-denied view (`pandora::errors.denied`) hosts may opt into.
  - WCAG AA contrast for text and controls in both themes, and full
    `prefers-reduced-motion: reduce` support.
  - `docs/visual-identity.md` documents how a host overrides the brand safely.

- **Phase 2 — Tools and approvals.** An agent can now touch the application, under five
  independent layers of authorization:
  - `Tool` base class with typed input, Laravel validation rules, declared risk level, versioning,
    aliases, groups and deprecation. The JSON schema shown to the model is **generated** from the
    same rules that validate what it sends, so the advertised interface and the enforced one cannot
    drift; a rule that cannot be expressed fails at registration rather than mid-conversation.
  - `ToolRegistry` (config or opt-in discovery — never the database, never a model), resolving by
    name, alias and `name@version`.
  - The five layers: registry → agent allowlist → tenant restriction → `ToolPolicy` →
    `Tool::authorize()`, the last checked against the **acting user**. Argument validation runs
    before the policy and again after any argument modification.
  - `ToolPolicy` with all five outcomes. Argument modification is applied, diffed, audited and shown
    on the approval card — never silent.
  - `pandora_tool_executions` and `pandora_approvals`; `ExecuteToolCall` and `ResumeApprovedRun`
    jobs; idempotency keys over canonicalised arguments; duplicate-call detection; fan-in so N
    parallel calls produce exactly one continuation.
  - Approvals with `once` / `run` / `remembered` scopes, expiry, comments, and transactional
    single consumption. A run waiting for a human holds no job.
  - `AskUser` and the `waiting_for_user` resume path via `Pandora::reply()`.
  - Eight built-in tools, each an allowlist over something the deployment configured. Registering
    installs them; each agent must still be granted each one.
  - Tools and Approvals pages, tool and approval cards in chat, argument diffs rendered openly in
    the run trace, `pandora:tool:list`.
  - `docs/guides/tools.md` and `docs/development/phase-2-acceptance.md`.

- **Phase 3 — Providers and routing.** A choice of minds, a bill, and a credential that is
  genuinely hard to leak:
  - `AnthropicProvider` and `GeminiProvider`, both against Laravel's HTTP client with no vendor SDK,
    joining `OpenAiCompatibleProvider`. Ollama and OpenRouter are proven through the latter with
    their own error bodies rather than assumed compatible.
  - **One shared contract suite** — `src/Testing/ProviderContractTests` — that every adapter must
    pass, run entirely against recorded fixtures. It ships in `src/` on purpose, so an extension
    package can implement `ProviderFixtures` and prove its own adapter with it.
  - Encrypted, versioned credentials resolved per-agent → per-tenant → deployment → configuration,
    with rotation that leaves the previous key valid for a grace window. A resolved credential
    cannot be serialised, and masks itself in every debugging and encoding path.
  - `pandora_models` catalog with capabilities, context limits and pricing. A price must state its
    source and date or it is refused; stale pricing is flagged rather than quietly trusted; an
    unpriced model records `null` cost, never zero. `pandora:model:sync`.
  - `DeterministicModelRouter` (ADR-0006) with tenant restrictions applied before routing, fallback
    chains, capability filtering, and every hop recorded on the run trace. Failover distinguishes
    outages from rate limits from context overflows from malformed requests, and an exhausted chain
    fails with the last provider's reason.
  - Provider health probes with hysteresis — a run of failures to degrade, one success to recover —
    consumed by the router and the Providers page.
  - `pandora_usage_records`, one row per model call, with cost in micro units stamped with the
    pricing source and date it used. Budgets at run, conversation, agent, tenant and deployment
    scope, enforced **before** the request rather than after the response.
  - Providers and Usage control-center pages, `pandora:provider:test`, and
    `docs/guides/providers.md`.
  - `pandora:flush` for clearing conversations, runs, traces and usage — keeping agents,
    credentials, the model catalog and settings, because losing those turns "clear the chats"
    into "set the whole thing up again". `--audit`, `--all` and `--tenant=` widen or narrow it.

- **Phase 3.5 — The Agents page.** The control center can now show you the thing the product is
  named for, and let you change it:
  - Agents index — source (class- or database-defined), model, autonomy level, status and run count,
    with search and source filters. A class definition deployed since your last visit appears
    without a manual sync.
  - Agent detail with six live tabs — Overview, Instructions, Models, Limits & Autonomy, Runs and
    Usage — plus seven tabs stubbed with the phase that fills them, so an operator who cannot find
    where tools are granted learns the page is coming rather than concluding it cannot be done.
  - Creating and editing database-defined agents, behind `pandora.agents.manage` (denied by default).
    New agents start disabled, at `observe_only`, with no tools.
  - **Class-defined agents are honest about what you cannot change here.** The fields a definition
    owns are shown as stated values naming their class, and a write to one is refused rather than
    accepted — an accepted write would look saved until the next deploy silently reverted it. The
    refusal rejects the whole save, never part of it.
  - `agent.created`, `agent.updated` (carrying the changed keys with before and after values) and
    `agent.deleted` audit actions.

- **Phase 4 — Automation.** Pandora can now act without a human in the moment, on a leash.
  Verified on SQLite, MySQL 8.4, MariaDB 11 and PostgreSQL 17, and driven by a human in a real
  application:
  - `Automation` entity with all six trigger types — one-off, cron, interval, event, webhook and
    heartbeat — each with its own timezone, condition, concurrency policy, misfire policy, retry
    policy, autonomy level and autonomy budget. Four migrations: `automations`, `automation_runs`,
    `webhook_deliveries`, `observations`.
  - **An occurrence fires exactly once.** Its idempotency key is derived deterministically from
    `(automation, occurrence)` and uniquely indexed, and the insert *is* the claim — so two
    schedulers, a queue retry and a duplicated delivery all converge on one run, decided by the
    database before anything expensive has happened.
  - One Laravel scheduler entry, registered by Pandora itself, drives everything. Occurrences are
    computed in each automation's own timezone, so a 9am schedule stays 9am across daylight saving
    rather than moving twice a year.
  - **ADR-0009's autonomy levels are now enforced, not merely stored.** `ToolGatekeeper` gained an
    autonomy layer, and every run records the level it ran at. `observe_only` and `suggest` deny a
    mutating tool call; `act_with_approval` pauses for a human on anything mutating whatever the
    policy waived. The layer lives in the gatekeeper rather than in `ToolPolicy` precisely because a
    policy is the layer a host replaces.
  - **An automation can never widen what its agent may do.** The effective level is the lower of the
    two, on every path — the scheduler, the event listener, the webhook and the manual run button.
  - Autonomy budgets in occurrences per rolling window. Exhausting one disables the automation and
    notifies an admin, because one that merely skipped would keep trying forever and nobody would
    learn it was broken.
  - `Pandora::on(SomeEvent::class)->when(...)->map(...)->run('agent')` for code-declared event
    bindings, alongside database automations bound to an event class. Listeners are attached only for
    classes something actually names — never a wildcard.
  - Signed, replay-protected webhooks, one endpoint per automation. HMAC-SHA256 over
    `"{timestamp}.{raw body}"` with constant-time comparison; replay refused by a unique
    `(automation, signature)` insert rather than by a timestamp window, which is not a replay defence.
    Secrets are stored encrypted, hidden from serialisation, and shown once.
  - Conditional polling with conditions named in the row and defined in `config/pandora.php`. A name
    the registry does not know refuses the occurrence rather than guessing — or executing.
  - The goal queue: `propose_follow_up` lets an agent propose work for itself and schedules nothing.
    Promotion is a human act behind `pandora.automations.manage` and produces a disabled one-off
    automation at `observe_only`.
  - Automations index and detail pages, the agent's Automations tab, a sidebar entry, and
    `pandora:automation:list` / `:run` / `:tick`.
  - Every occurrence is recorded, **including the ones that produced no run**, with a reason — "it
    never fired" and "it fired and declined" are different incidents.
  - `automation.created`, `.updated`, `.deleted`, `.enabled`, `.disabled`, `.fired`, `.refused`,
    `.budget_exhausted`, `webhook.rejected`, `observation.proposed`, `.promoted` and `.dismissed`
    audit actions.

### Fixed
- **A replayed webhook left no evidence anywhere.** Replay protection is a unique
  `(automation, signature)` insert, so the duplicate could not record itself as a row — making it the
  one rejection with nothing to show for it, and letting a sender with broken retry logic stay
  invisible. Repeats are now counted on the delivery they duplicate (`replay_count`,
  `last_replayed_at`) and audited like every other rejection. The Deliveries table shows the count,
  and the History tab of a webhook automation now says where refused deliveries actually live.
- **Pandora now works in an application that uses immutable dates.** A host with
  `Date::use(CarbonImmutable::class)` — a suggestion in Laravel's own default `AppServiceProvider` —
  got a fatal `TypeError` on the Automations page, because Phase 4 typed its date parameters and
  returns as `Illuminate\Support\Carbon`, which `CarbonImmutable` is not. Every date crossing a
  Pandora boundary is now typed `CarbonInterface`, which both satisfy.
- A date field was reported as changed on every save of an automation, because two `Carbon` objects
  were compared with `!==` — identity, not value. That put a spurious entry in the audit log each
  time somebody edited a schedule, defeating the one question the per-tab diff exists to answer.
- `AutomationRun::keyFor()` no longer rewrites its caller's argument to UTC as a side effect.
- **The CI database matrix was not testing databases.** All three "engine" jobs ran SQLite, because
  the package test case hardcoded the connection and overrode the `DB_CONNECTION` the workflow set.
  Three passing jobs that assert nothing are worse than no jobs at all. The suite now genuinely runs
  on MySQL 8.4, MariaDB 11 and PostgreSQL 17, and making it real found three defects:
  - An inbound webhook whose delivery insert hit any query error — a deadlock, a lock-wait timeout —
    was answered "already processed" and dropped. Only a genuine uniqueness clash means replay now.
  - Two test fixtures used 27- and 28-character ULIDs. SQLite stores an over-long value into
    `char(26)`; MySQL refuses the insert.
  - Two assertions compared JSON arrays by exact key order, which MySQL's native JSON type
    normalises and SQLite preserves — they were asserting the engine, not the behaviour.
- `migrate:rollback` in the portability test now works by path rather than by `--step`, whose meaning
  has changed between Laravel versions. This test had been failing in CI for two phases while passing
  locally against the committed lock file.
- `pandora:install` publishes the migrations an existing installation is MISSING, instead of
  skipping the step because some are already present. An upgrade that added a table previously left
  the host on the old schema, and the first symptom was a missing-table error in a page nobody
  associates with a package update. A migration the host has edited is still never overwritten
  without `--force`.
- The Providers page no longer answers 403 to an ordinary user. Which providers exist and whether
  they are answering is what somebody debugging a broken chat needs; credentials and prices still
  require `pandora.providers.manage`.
- The sidebar hides links the current user may not open. A control center whose own navigation is
  half forbidden teaches people to ignore authorization errors.
- `pandora.usage.view` is granted by default alongside `access` and `chat`. Knowing how many tokens
  were spent cannot cause harm; `pandora.costs.view` stays denied because knowing what they cost
  can.

### Security
- Tenant isolation, session isolation, broadcast authorization and secret redaction are enforced and
  covered by dedicated tests in `tests/Security/`.
- **A provider credential never leaves the adapter.** It is resolved inside the method that builds
  the HTTP request and dropped when that returns: never on a job payload, never in a run step, never
  in a broadcast, never in an audit entry, never in a log. `tests/Security/SecretLeakTest` drives a
  real run and then reads every durable artefact looking for the key.
- Terminal error messages are redacted where they are written rather than at each call site, because
  providers echo credentials back in their own error text.
- One tenant cannot resolve another tenant's credential, and a fallback chain cannot route out of a
  tenant's permitted model list.
- No test in the suite can reach a network: stray HTTP requests throw.
- Run steps and audit logs are immutable at the model layer, not by convention.
- An agent cannot do what the person it acts for could not: tool authorization is checked against
  the actor, and a system actor carrying no `Authorizable` is refused rather than waved through.
- Approval resolution is race-safe (threat T14), and an approved call is re-validated and
  re-authorized at execution time, not only when it was decided.
- Tool arguments and results are redacted in run steps, broadcasts, approval cards and the audit
  log. Only the copy that will be executed keeps its real values.

### Notes
- 728 tests / 2,509 assertions passing; PHPStan level 8 clean; Pint clean.
- Memory, automations, skills, MCP and messaging channels are not implemented —
  see `docs/roadmap.md`.
- Bedrock, Azure OpenAI, Mistral, Groq, xAI, Together and DeepSeek remain official extensions rather
  than core adapters.
- The license is provisional pending owner confirmation — see `LICENSE.md`.
