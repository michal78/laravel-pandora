# Installation

## Requirements

| | |
|---|---|
| PHP | 8.3+ |
| Laravel | 13 |
| Database | MySQL 8.4, MariaDB 11, PostgreSQL 17 — the versions CI runs — or SQLite for development (see below). Other versions are untested. |
| Queue | any Laravel queue driver |
| Livewire 4 | optional — required only for the control center |
| Reverb | optional — the packaged UI polls and loads no Echo client; broadcasts are for hosts that wire their own |
| Redis / Horizon | optional — never required by the core runtime |
| Vector database | optional — never required; default memory retrieval is lexical |

### A word about SQLite

Pandora **supports SQLite and always will**. It is Laravel's default for a new application, its own
test suite runs on it, and a package that could not be installed into a fresh `laravel new` app would
be a package nobody evaluates. Every migration and every portability rule in
`docs/architecture/database-model.md` exists to keep all four engines working.

For **production**, prefer a server engine — and the reason is specific to what Pandora does rather
than a general preference. The execution model is concurrent by design: queue workers take row locks
on runs, the automation scheduler claims occurrences with a unique insert, and webhook replay
protection depends on two processes racing the same index and exactly one winning. SQLite serialises
writers across the whole database, so under more than one worker those paths do not fail cleanly —
they surface as `database is locked`.

Use SQLite for development, tests, CI and single-worker deployments. Use MySQL, MariaDB or
PostgreSQL where more than one thing runs at once.

## Install

```bash
composer require michal78/laravel-pandora
php artisan pandora:install
```

The installer is **idempotent** — safe to run repeatedly. It publishes config and migrations, asks
whether to migrate (default yes), and explains the remaining setup. It deliberately creates **no
default agent**. With `--no-interaction` it takes the default and migrates. `--no-migrate` skips
migrating, and `--force` overwrites published files.

This is the output of `pandora:install --no-interaction` on a fresh Laravel 13 skeleton under
Orchestra Testbench, with SQLite. The migration list is shortened; there are 32:

```text
   INFO  Installing Pandora.

  config/pandora.php ............................................... published
  migrations ....................................................... published

   INFO  Running migrations.

  2026_12_05_215629_create_pandora_agents_table ................. 16.03ms DONE
  2026_12_05_215630_create_pandora_conversations_table .......... 25.22ms DONE
  ...
  2026_12_05_215700_name_pandora_embeddings_vector_index_by_prefix  0.03ms DONE


   INFO  Remaining setup.

  1. Queue
     Pandora runs agents on a queue -- a web request is never held open for a run.
  ...
  7. Authorization
     Pandora defines a gate per ability. By default any authenticated user may access
     and chat, and every administrative ability is DENIED. Define gates of the same
     name in your application to take control.

  Then open /pandora, and run php artisan pandora:status to check things over.

   INFO  Pandora is installed.
```

Two of the installer's own sentences are less accurate than this guide. Its "Realtime" step says
Reverb streams runs live; the packaged UI does not load Echo and polls instead (see
[Realtime](#realtime-optional)). Its "Authorization" step omits `usage.view`, which is also allowed
by default.

## Upgrading

```bash
composer update michal78/laravel-pandora
php artisan pandora:install
```

Running the installer again is the upgrade. It publishes only the migrations your application does
not have yet — recognised by what they migrate, not by their timestamp — runs them, and leaves your
published config alone. Read the release's section of `CHANGELOG.md` first: a breaking change says
there what to do.

**Your published `config/pandora.php` does not need to be re-published.** Pandora merges its own
defaults underneath it at every depth, so a setting added in a later release takes the package
default until you set it yourself, rather than going missing. Two kinds of value are yours outright
and are never merged into:

- **Lists**, such as `context.providers` or `tools.registered` — your list is your pipeline, in your
  order. A context provider added in a later release is announced in the CHANGELOG; add it to your
  list if you want it.
- **Collections of named entries** — `providers.connections`, `workspaces.roots`, `memory.stores`.
  A connection you deleted stays deleted.

## Two installation modes

### Headless framework mode

Use agents, tools and jobs from your own code with no routes, views or Livewire.

```php
// config/pandora.php
'ui'     => ['enabled' => false],   // no control center (PANDORA_UI_ENABLED)
'routes' => ['enabled' => false],   // also withdraws the automation webhook route (PANDORA_ROUTES_ENABLED)
```

`ui.enabled` alone is enough to drop the control center. Turning `routes.enabled` off as well removes
the webhook endpoint, which automations of type `webhook` need. The MCP server route has its own
switch, `mcp.server.enabled`, which is off by default.

### Full control-center mode (default)

Adds routes at `/pandora`, the Livewire pages, the views and the broadcast channels. Requires
`livewire/livewire`.

The control center needs no build step and no bundler. Its brand assets are served from the package
by default; publish them so your web server serves them instead:

```bash
php artisan vendor:publish --tag=pandora-assets
```

Files land in `public/vendor/pandora`, and published copies always win over the packaged ones. See
[visual identity](../visual-identity.md) for theming and how to substitute your own brand.

## Queue

Pandora is queue-first: a web request may *start* a run but never performs one.

```bash
php artisan queue:work
```

Queue names default to `null`, meaning everything collapses onto your default queue. Split them when
agent turns should not wait behind tool calls, scheduled automations or maintenance:

```env
PANDORA_QUEUE_AGENTS=pandora-agents
PANDORA_QUEUE_TOOLS=pandora-tools
PANDORA_QUEUE_AUTOMATION=pandora-automation
PANDORA_QUEUE_MAINTENANCE=pandora-maintenance
```

Those four are the only queue keys Pandora reads. A worker must listen on every queue you name, or
the jobs routed there wait forever.

## Realtime (optional)

The packaged control center does not need a broadcaster. Its layout loads no Laravel Echo client.
The chat, runs and run-detail pages poll the database every `pandora.realtime.poll_interval_ms`
(2,500 ms by default) while a run is active, and stop polling when nothing is running. A streamed
answer is written to the database as it arrives, so each poll shows more of it.

Pandora still emits broadcast events when `pandora.realtime.enabled` is true (the default):
run state changes, assistant deltas, completed assistant messages and new messages. The channel
authorization routes are registered too. The Livewire components listen for those events. They hear
them only if the host loads Echo into the page, for example by publishing the views and adding Echo
to its copy of `pandora::layouts.app`. A host that wants that installs a broadcaster as usual:

```bash
composer require laravel/reverb
php artisan reverb:install
php artisan reverb:start
```

To stop Pandora broadcasting and registering its channel routes:

```env
PANDORA_REALTIME_ENABLED=false
```

The packaged pages behave the same either way. `pandora:status` prints `Realtime ... enabled` or
`polling fallback` from this flag alone. It does not tell you whether a broadcaster is running, or
whether any page is listening.

## Configure a provider

The default is the built-in `fake` provider, which needs no credentials and is useful for confirming
the installation works before any key exists.

```env
PANDORA_PROVIDER=openai
PANDORA_OPENAI_API_KEY=sk-...
PANDORA_MODEL=gpt-4o-mini
```

Any OpenAI-compatible endpoint works through the same adapter — Ollama, OpenRouter, vLLM,
llama.cpp, LM Studio:

```env
PANDORA_PROVIDER=ollama
PANDORA_OLLAMA_BASE_URL=http://localhost:11434/v1
PANDORA_MODEL=llama3.2
```

## Authorization

Pandora ships **no authentication** and integrates with your existing guards. It defines a gate per
ability. By default any authenticated user may `access`, `chat` and `usage.view` (token counts, not
costs), and **every other ability is denied**. Define gates of the same name to take control — yours
always win:

```php
// app/Providers/AppServiceProvider.php
Gate::define('pandora.access',        fn (User $user) => $user->hasTeamAccess());
Gate::define('pandora.agents.manage', fn (User $user) => $user->isAdmin());
Gate::define('pandora.costs.view',    fn (User $user) => $user->isAdmin());
```

Which page needs which ability is listed in [control-center access](access.md).

## Verify

```bash
php artisan pandora:status
php artisan pandora:agent:list
```

On the fresh install above, before any agent is registered:

```text
   INFO  Pandora status.

  Version .............................................................. 0.2.2
  Default provider ...................................................... fake
  Default model ................................................... fake-model
  Realtime ........................................................... enabled
  Control center ..................................................... enabled
  Tenancy ...................................................... single-tenant

   INFO  Providers.

  fake ............................................................... default
  openai .......................................................... configured
  anthropic ....................................................... configured
  gemini .......................................................... configured
  ollama .......................................................... configured
  openrouter ...................................................... configured

   INFO  Agents.

   WARN  No agents registered. This is the default -- Pandora creates none for you.


   INFO  Automation.

  Enabled automations ................................................... none
  Next occurrence .......................................... nothing scheduled
  Last fired ........................................................... never

   INFO  Runs.

  total .................................................................... 0
  Conversations ............................................................ 0
```

```text
   WARN  No agents registered.

  Add an AgentDefinition class to `pandora.agents.definitions` in config/pandora.php.
```

"configured" means a connection exists in `providers.connections`, not that it has a key or answers.
`pandora:provider:test` sends a real request (see [providers](providers.md)). "Control center" reads
`unavailable` when Livewire is not installed and `headless` when `ui.enabled` is false.

## Changing the namespace

The namespace is `Pandora\`, PSR-4 rooted at `src/`. To change it, edit two keys in `composer.json`
(`autoload.psr-4` and `extra.laravel`), run a project-wide replace of `Pandora\` and
`composer dump-autoload`. No namespace string is hard-coded in config, views or migrations.

---

## Verified installation: a worked example

Pandora was installed into a real Laravel 13 application to prove these instructions. This is a
record of that installation, made at an earlier version. Its commands are not re-run for each
release; the output quoted earlier in this guide is. The environment, for reference:

| | |
|---|---|
| Laravel | 13.19 |
| PHP | 8.5.8 (Sail container) |
| Database | MySQL 8.4 |
| Queue / cache | Redis |
| Broadcasting | `log` — no Reverb; the packaged UI polls in any case |

### Local path installation

While developing the package alongside an application, consume it through a Composer `path`
repository rather than copying it into `vendor/`:

```jsonc
// composer.json
"repositories": [
    {
        "name": "laravel-pandora",
        "type": "path",
        "url": "/absolute/path/to/laravel-pandora",
        "options": { "symlink": true }
    }
],
"require": {
    "michal78/laravel-pandora": "@dev"
}
```

Under Laravel Sail the package must also be visible **inside** the container, or Composer cannot
resolve the path. Mount it at the same absolute path in `compose.yaml`:

```yaml
services:
    laravel.test:
        volumes:
            - '.:/var/www/html'
            - '/absolute/path/to/laravel-pandora:/absolute/path/to/laravel-pandora'
```

Then `sail up -d` to apply the mount and `sail composer update michal78/laravel-pandora`.

### The sequence

```bash
sail composer update michal78/laravel-pandora
sail artisan pandora:install
sail artisan migrate
sail artisan pandora:status
```

Register an agent class in `config/pandora.php` under `agents.definitions`, then confirm it:

```bash
sail artisan pandora:agent:list
sail artisan pandora:agent:run echo "Hello" --trace
```

### Seeing streaming without a provider key

The built-in `fake` provider echoes the last user message when its script is exhausted, so a fresh
installation works before any credentials exist. It streams instantly by default, which is what
tests want. Pace it to make a run last long enough to watch:

```dotenv
PANDORA_FAKE_CHUNK_DELAY_MS=60
```

The chat page polls every 2.5 seconds, so a paced answer grows in steps, one per poll, not token by
token.

### A worker is required

The chat UI dispatches runs to the queue — a web request is never held open for a run. Nothing will
appear to happen until a worker is running:

```bash
sail artisan queue:work
```
