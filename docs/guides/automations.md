# Automations

> An automation starts a run without anybody typing — on a schedule, on a Laravel event, or on a
> signed webhook. Everything else in Pandora runs because a person pressed something; this is the
> part that does not, which is why it is the part with a leash on it.

Read `docs/adr/0009-bounded-autonomy.md` first if you have not. The short version: proactive
behaviour is genuinely useful and genuinely the most dangerous thing to install into an application
serving real customers, so Pandora reproduces the capability and removes the ambiguity. Every
autonomous action is attributable to a trigger, a policy decision and a budget.

## 1. The one thing you have to set up

Pandora registers its own scheduler entry. You add nothing to your application's `routes/console.php`
or `Kernel`. But something has to call Laravel's scheduler, which on most hosts is one cron line:

```
* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
```

If that line is missing, **every automation will look broken and none of them will be**. The
Automations page says so when nothing has ever fired, and `pandora:status` shows when an automation
last fired, because this is by far the most common cause of "the automation doesn't work":

```bash
php artisan pandora:status
```

```
   INFO  Automation.

  Enabled automations ...................................................... 1
  Next occurrence ...................... 2026-12-06 09:00:00 Europe/Copenhagen
  Last fired ................ never -- is `schedule:run` running every minute?
```

"Last fired" is the newest `last_run_at` across your automations, which is written only when an
occurrence becomes a run. It is not a scheduler heartbeat: a scheduler that ticks every minute but
finds nothing due, or whose occurrences are all skipped or refused, still reads "never". Treat the
warning as the likeliest cause, not as proof.

To drive the tick yourself instead, set `automation.schedule.enabled` to `false` and run
`php artisan pandora:automation:tick` on your own cadence.

The master switch is `automation.enabled` (`PANDORA_AUTOMATION_ENABLED`). With it off, the tick
dispatches nothing, the webhook route answers 404 and no event listener is attached
(`pandora:automation:run` still fires an occurrence by hand). It is read as a
boolean: `true`, `1`, `on` and `yes` mean on; `false`, `0`, `off`, `no` and the empty string mean off.
A value that is none of those falls back to the default, which is on. (Earlier releases read `1` and
`on` as *off*, because they arrive from `env()` as strings.) The same reading applies to
`PANDORA_AUTOMATION_SCHEDULE` and `PANDORA_WEBHOOKS_ENABLED`.

## 2. Anatomy

| Field | What it decides |
|---|---|
| `trigger_type` | What wakes it: `one_off` · `cron` · `interval` · `event` · `webhook` · `heartbeat` |
| `timezone` | The zone occurrences are computed in — **not** the server's |
| `condition` | A named check, defined in your config, evaluated before a run is created |
| `prompt` | What the agent is asked. Empty means "decide whether anything needs doing, and report" |
| `autonomy_level` | How far the agent may go — **clamped to the agent's own level** |
| `autonomy_budget_runs` | How many times it may wake per window before it turns itself off |
| `concurrency_policy` | What to do when the previous run has not finished |
| `misfire_policy` | What to do about occurrences that were due while nothing was running |
| `retry_policy` | How many consecutive *dispatch* failures before it disables itself (`disable_after_failures`, default `automation.retry.disable_after_failures`, 5) |

Every automation binds to exactly one agent, and inherits that agent's model, tools, instructions and
limits. An automation is a *schedule*, not a second kind of agent.

## 3. Timezones

Cron expressions are evaluated in the automation's own timezone. A "9am daily" report configured by
somebody in Copenhagen, stored against a server running in UTC, moves by an hour twice a year — and
because it is right for months at a time, the person who configured it experiences that as Pandora
being unreliable rather than as a timezone bug.

Set the timezone to the one the person who owns the schedule thinks in. Across a daylight saving
boundary the occurrence stays at 09:00 local and moves in UTC, which is the correct answer.

## 4. Autonomy, and why an automation can never widen it

An automation carries an autonomy level, and the level a run actually gets is **the lower of the
automation's and the agent's**:

```
agent: suggest          automation: act_within_policy   →  run: suggest
agent: act_within_policy automation: observe_only        →  run: observe_only
```

If it worked the other way, the Automations page would be a privilege escalation surface: anybody who
could schedule an `observe_only` agent could schedule it to act. To give an automation more rope,
raise the *agent's* level — deliberately, on the agent's own page.

The clamp is enforced in `ToolGatekeeper`, not in `ToolPolicy`. A policy is the layer you replace;
binding your own must not silently remove the leash.

| Effective level | A mutating tool call |
|---|---|
| `observe_only` | Denied. The agent reads and reports. |
| `suggest` | Denied. The agent may `propose_follow_up` instead. |
| `act_with_approval` | Pauses for a human, whatever the tool's risk level and whatever the policy waived. |
| `act_within_policy` | Proceeds; the tool policy and approvals decide as usual. |

A run started by a person carries **no** autonomy level, and that is meaningful rather than missing:
somebody is watching, and the tool policy and approvals are the boundary.

## 5. The autonomy budget

`BudgetGuard` already bounds what a run may *spend*. What it cannot catch is an automation that wakes
every minute and returns immediately: each run is cheap, the total is not, and no per-run token limit
is ever reached.

So autonomy is budgeted in **occurrences per rolling window**. Exhausting it does not skip the
occurrence — it disables the automation and notifies whoever you nominated in
`automation.autonomy.notify`. An automation that merely skipped would keep trying forever and nobody
would learn it was broken.

Only occurrences that became runs are charged. A condition that keeps returning false cannot burn a
healthy automation's budget.

The budget is checked before `cancel_previous` supersedes anything, so an exhausted budget leaves the
live run alone rather than cancelling it and starting nothing.

Two policies can switch an automation off, and the audit log says which fired. The autonomy budget
records `automation.budget_exhausted`; the retry policy records `automation.failure_limit_reached`.
Both carry `disabled_by` (`autonomy_budget` or `retry_policy`) in their metadata, set `disabled_at`
and `disabled_reason` on the row, and notify `automation.autonomy.notify`. Re-enabling an automation
from the Automations list resets its failure count.

The retry policy counts failed *dispatches* — an occurrence that threw after it was claimed (see
§12) — and counts each occurrence once, however many times the queue retries it. A run that was
created and then failed on its own (a provider error, a timeout) does not count toward it, and a
successful dispatch resets the count to zero.

## 6. Exactly once

Two schedulers, a queue retry, a duplicated webhook delivery and a replayed event all converge on one
guard: an occurrence has a deterministic idempotency key derived from `(automation, occurrence
timestamp)`, that key is uniquely indexed with the automation, and **the insert is the claim**.

Nothing downstream re-checks, because by the time anything downstream runs the model has been called.

The thing everybody writes first — `if ($automation->last_run_at < $due)` — is a check-then-act race
whose window is a database round trip. It fails precisely under the load that made you run two
schedulers.

## 7. Conditions

A condition is **named** in the automation and **defined** in your configuration:

```php
// config/pandora.php
'automation' => [
    'conditions' => [
        'unshipped_orders' => fn (array $arguments): bool =>
            Order::whereNull('shipped_at')->where('placed_at', '<', now()->subDay())->exists(),
    ],
],
```

Same rule as tools, jobs and readable config keys: the database says *which*, your version-controlled
configuration says *what*. A callable read out of a database row is remote code execution with extra
steps, and an automations page is exactly the surface an attacker would want it on.

A name that is not registered **refuses** the occurrence. It does not evaluate true and it does not
evaluate false — an automation whose condition was renamed out from under it must stop, not guess.

## 8. Event triggers

Two ways, and both are wanted.

**In code**, for what belongs in version control:

```php
// A service provider's boot()
Pandora::on(OrderShipped::class)
    ->when(fn (OrderShipped $e) => $e->order->isInternational())
    ->map(fn (OrderShipped $e) => ['reference' => $e->order->reference])
    ->autonomy(AutonomyLevel::ObserveOnly)
    ->run('logistics');
```

**In the database**, for what an operator adds at 3am: an automation of trigger type `event` with an
`event_class`.

What the agent is asked is `withPrompt()` if you gave one, or "`OrderShipped` fired. Decide whether
anything needs doing, and report." A database event automation uses its `prompt` the same way.

`map()` decides what of the event is *recorded*: its result is stored on the run, under
`metadata.context.payload`, where your own code and the run record can read it. It is **not** added
to the model's prompt — no built-in context provider reads run metadata — so the agent does not see
the mapped values unless a tool or a custom context provider of yours fetches them. Without `map()`
nothing of the event object is stored at all, only its class name. That is the safe default: an
event is application internals and frequently carries a whole Eloquent model, and serialising one
is how a customer's address ends up somewhere nobody meant it to. A database event automation
records only the class name; it has no `map()`.

Listeners are attached only for classes something actually names. Pandora never registers a wildcard
listener, so an application with no event automations pays nothing. The flip side is that listeners
are attached once, when the application boots. A new database event automation for an event class
nothing was listening to does not take effect in a long-lived process — a queue worker, Horizon,
Octane — until that process restarts (`php artisan queue:restart` for workers). Adding a second
automation for a class that already has a listener needs no restart, because the automations for a
class are looked up each time the event fires.

## 9. Webhooks

Each webhook automation *is* its own endpoint:

```
POST /pandora/webhooks/{slug}
X-Pandora-Signature: t=1754400000,v1=<hex sha256 hmac>
```

`v1` is `hash_hmac('sha256', "{timestamp}.{raw body}", $secret)`. The timestamp is inside the MAC, so
it cannot be rewritten, and a delivery outside `webhooks.tolerance_seconds` is refused.

**Timestamp tolerance is not replay protection.** The window has to be generous enough to survive
clock skew, and inside it the same request can be sent as often as anybody likes. Replay is refused by
a unique `(automation, signature)` insert — the only defence that holds behind a load balancer, where
no single process sees every delivery.

`v1` must be exactly 64 hexadecimal characters; anything else is `malformed_signature`.

| Status | Meaning |
|---|---|
| `202` | Accepted. Not `200` — the work is not done |
| `401` | Signature missing, malformed, wrong, or stale |
| `404` | No such automation, disabled, no secret, or another tenant's |
| `409` | Already delivered — counted on the delivery it duplicates, not stored as a second row |
| `413` | Body over `webhooks.max_payload_bytes` |

The 404 covers four different situations on purpose. A caller learning which one applied is being
handed an oracle for enumerating your automations. (A 404 for a slug with no automation, or a
disabled one, leaves no record; every other rejection, including a missing or malformed signature
header, is recorded as a rejected delivery and audited as `webhook.rejected`.)

A `202` means the delivery authenticated and was handed to the dispatcher, **not** that a run
exists. The body is `{"accepted": true, "run_id": "..."}`, and `run_id` is `null` when the
occurrence was skipped by its condition or refused by a policy (concurrency, autonomy budget, a
disabled agent). The occurrence row in History says which. A dispatch that throws — the `failed`
outcome in §12 — is not caught by the controller and surfaces as a `500`; because the delivery was
already recorded, the sender's retry of the same signed request is then answered `409`, so look at
History rather than retrying blindly.

The body is decoded (a non-JSON body is kept as `{"body": "..."}`), redacted and stored on the
delivery, and passed to the run under `metadata.context.payload`. As with `map()` above, it is not
added to the model's prompt; the agent is asked the automation's `prompt`.

**Tenancy.** The webhook route runs only `automation.webhooks.middleware` (empty by default) — there
is no session or user to resolve a tenant from. Under `tenancy.strict`, an automation that belongs to
a tenant is invisible unless your `TenantResolver` can resolve that tenant from the webhook request
itself, for example from the host name, or a middleware you add to `automation.webhooks.middleware`
sets it. Otherwise every delivery to that tenant's automation is a `404`. Without strict mode, a
request with no resolved tenant looks the slug up across all tenants.

Secrets are generated in the control center, stored encrypted, hidden from serialisation, and shown
**once**. Rotating invalidates every signature made with the old one, so update the sender first.

Routes sit outside the control center's middleware: an inbound webhook has no session, no CSRF token
and no authenticated user, and asking it for any of those only means an integrator disabling
middleware until it works. The signature is the authentication.

## 10. Misfire and concurrency

Both default to `skip`, and both defaults exist because the alternative fails quietly.

**Misfire** — a worker down for six hours must not come back to three hundred and sixty queued runs,
every one of them stale, every one costing money to discover it is stale. `run_once` catches up with
exactly one; `run_all` is bounded by `misfire.max_catch_up`, because an unbounded catch-up is the
outage twice and the second time it is self-inflicted.

**Concurrency** — an hourly automation whose run takes ninety minutes accumulates workers under
`allow` until the queue stops moving, and the only symptom is that everything else got slow. The
policy applies to runs *this automation* started, so an automation sharing an agent with the chat page
is never blocked by somebody typing.

## 11. The goal queue

An agent may propose work for itself with the `propose_follow_up` tool. It writes a pending
observation and schedules nothing. Promotion is a human act behind `pandora.automations.manage`, on
the Automations page, and it produces a **disabled one-off automation at `observe_only`**:

- Disabled, because approving the idea is not approving the schedule.
- One-off, because the agent's suggested cron is advisory — it proposes *when*, you decide *whether*.
- `observe_only`, because approving an idea is not approving the agent acting on it.

The prompt is copied verbatim. Paraphrasing it would mean the thing that runs is not the thing that
was reviewed.

The tool is `low` risk despite being about scheduling, because it changes nothing — which is what lets
an `observe_only` agent still use it. That is exactly what `observe_only` should mean: watch, and tell
me.

## 12. Reading the history

Every occurrence is a row, **including the ones that produced no run**, with a reason. "It never
fired" and "it fired and declined" are different incidents, and a silence is indistinguishable from a
scheduler that stopped last Tuesday.

An occurrence is what the automation **ran**. An inbound delivery refused before it got that far — a
wrong signature, a stale timestamp, a repeat — never became one, so it is on the **Webhook** tab
under Deliveries rather than in History. A replay is the awkward case: replay protection *is* a
unique insert, so the duplicate cannot be its own row, and it is counted on the delivery it
duplicates instead. `replay_count` climbing is how a sender with broken retry logic announces
itself.

| Outcome | What happened |
|---|---|
| `dispatched` | A run was created |
| `skipped` | The condition said no, or named something unregistered |
| `refused` | A policy said no — concurrency, autonomy budget, a disabled or missing agent |
| `failed` | The dispatch itself threw after the occurrence was claimed |

A `failed` occurrence stores the error code (`reason`) and the redacted message (`error`), links the
run if a synchronous run got far enough to create one, is logged, and is audited as
`automation.failed`. The exception is rethrown so the queue retries the job, and a retry re-claims
the `failed` row instead of bouncing off its own idempotency key. Every other outcome is final.

## 13. Console

```bash
php artisan pandora:automation:list          # enabled ones, with next run in their own zone
php artisan pandora:automation:list --all    # including disabled
php artisan pandora:automation:run <slug>    # fire one occurrence now
php artisan pandora:automation:run <slug> --sync
php artisan pandora:automation:tick          # what the scheduler calls
```

Run against an application with one enabled cron automation and one disabled webhook automation,
both on the quick start's `support` agent:

```
$ php artisan pandora:automation:list --all
+----------------+---------+---------+-----------+-------------------+--------------+---------------------+---------+
| Slug           | Agent   | Trigger | Schedule  | Timezone          | Autonomy     | Next run            | Enabled |
+----------------+---------+---------+-----------+-------------------+--------------+---------------------+---------+
| morning-digest | support | cron    | 0 9 * * * | Europe/Copenhagen | observe_only | 2026-12-06 09:00:00 | yes     |
| order-webhook  | support | webhook | -         | UTC               | observe_only | -                   | no      |
+----------------+---------+---------+-----------+-------------------+--------------+---------------------+---------+

$ php artisan pandora:automation:run morning-digest

   INFO  Run [01m943fk0mf2nxbmg7smeza4p3] created.
```

An occurrence that produced no run exits `1` and says why, so a script can tell "it ran" from
"nothing happened". Here the automation names a condition that was never registered:

```
$ php artisan pandora:automation:run morning-digest

   WARN  No run was created (skipped): Automation [morning-digest] names condition [unshipped_orders], which is not registered in pandora.automation.conditions.
```

`pandora:automation:tick` prints nothing unless it queued something (`Queued N automation
occurrence(s).`), because it runs every minute and a line a minute is a log nobody reads.
`--sync` runs the agent in the console process and waits; without it the run is queued and the
command returns as soon as the run row exists.

A manual run bypasses the schedule and the misfire policy — you have decided the timing. It does not
bypass the condition, the concurrency policy or the autonomy clamp, because those describe what the
automation may do rather than when, and "I ran it by hand" is not permission for the agent to exceed
its level.

## 14. Abilities

| Ability | Grants |
|---|---|
| `pandora.access` | Reading the Automations page and an automation's history |
| `pandora.automations.manage` | Creating, editing, enabling, deleting, running, rotating secrets, promoting proposals |
| `pandora.prompts.view` | Reading and editing what an automation asks the agent |

Without `pandora.prompts.view` the prompt is never sent to the browser — not rendered, and not in the
Livewire snapshot either — and saving the Overview tab leaves the stored prompt untouched.

`pandora.automations.manage` is **denied by default**, on a fresh installation, to everybody. An
automation acts unattended, so being able to create one is administrative by definition — which
means a fresh install shows you the Automations page in read-only mode and no way to change
anything until you say who may.

Grant it by defining a gate of the same name anywhere in your application. Pandora registers its
permissive fallbacks only where no gate exists, so yours always wins:

```php
// AppServiceProvider::boot()
Gate::define('pandora.automations.manage', fn (User $user) => $user->isAdmin());
Gate::define('pandora.prompts.view',       fn (User $user) => $user->isAdmin());
```

There is no configuration switch for this and deliberately so: who may schedule unattended work is
an authorization decision, and authorization decisions belong in your code where they are reviewed,
not in a config file where they are copied.
