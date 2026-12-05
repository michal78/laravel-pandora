# Quick start

From nothing to a working, authorized, audited agent.

The README's quick start is the shortest path: one tool, one agent, the `fake` provider, and no API
key. This guide covers the same ground in more detail. It defines an agent pinned to a real
provider, runs it from code, watches it in the control center and tests it.

## 1. Define an agent

Agents can be database rows edited in the control center, or version-controlled classes. Classes are
authoritative for the fields they set, so a deploy always restores intended behaviour.

```php
<?php

namespace App\Agents;

use Pandora\Agents\AgentBlueprint;
use Pandora\Contracts\AgentDefinition;

final class SupportAgent implements AgentDefinition
{
    public function define(AgentBlueprint $agent): AgentBlueprint
    {
        return $agent
            ->name('Support')
            ->description('Helps customers resolve order problems.')
            ->instructions('Help customers resolve support issues. Be concise and factual.')
            ->model('openai', 'gpt-4o-mini')
            ->fallback(['openai/gpt-4o', 'ollama/llama3.2'])
            ->maxIterations(8)
            ->timeout(300);
    }
}
```

Each fallback entry is `provider/model` or `provider:model`; the router treats the two as
equivalent. A colon names a provider only when the part before it is a configured provider key, so a
bare Ollama tag such as `llama3:8b` still means that model on the agent's own provider. An entry
with no provider part stays on the agent's provider.

Register it:

```php
// config/pandora.php
'agents' => [
    'definitions' => [
        App\Agents\SupportAgent::class,
    ],
],
```

```bash
php artisan pandora:agent:list
```

The agent is synced into the database the first time it is looked up, so the list shows it with
`class` as its source. This is the output for the README's example agent, which pins no model, on a
fresh install under Orchestra Testbench:

```text
+---------+---------+--------+----------+-------+-----------------+---------+------+
| Slug    | Name    | Source | Provider | Model | Autonomy        | Enabled | Runs |
+---------+---------+--------+----------+-------+-----------------+---------+------+
| support | Support | class  | -        | -     | Suggest actions | yes     | 0    |
+---------+---------+--------+----------+-------+-----------------+---------+------+
```

An agent defined as above shows `openai` and `gpt-4o-mini` in those columns.

## 2. Run it

From the console:

```bash
php artisan pandora:agent:run support "Where is order 1234?" --trace
```

The agent above calls OpenAI, so this needs `PANDORA_OPENAI_API_KEY`. Its output is not quoted here
because it depends on the model. The same command against the README's example agent, which uses the
default `fake` provider, prints:

```text
   INFO  Running agent [support]...


You said: Where is order 1234?

  Run ............................................. 01m943bs41gczqeqx9kk406b7t
  State ............................................................ Completed
  Iterations ............................................................... 1
  Tokens ....................................................... 10 in / 8 out

   INFO  Trace.

  1. Context built (2 sections, ~219 tokens) ....................... succeeded
  2. Model routed (fake/fake-model — Configured default) ........... succeeded
  3. Model request (fake/fake-model) ................................. started
  4. Model response .................................................... 21 ms
  5. Final response ................................................ succeeded
```

The command exits `0` when the run completes and `1` when it fails. It exits `3` when the run stops
to wait for a human: an approval, a question to the user, or a pause. Scripts should treat `3` as
"waiting", not as success.

From application code — **queued**, which is what a web request should always do:

```php
use Pandora\Facades\Pandora;

$run = Pandora::agent('support')
    ->forUser($user)
    ->dispatch("Order {$order->getKey()}: the customer says it has not arrived.");

return redirect()->route('pandora.runs.show', $run);
```

Put what the model needs to know in the message. `withContext([...])` exists on the builder, but it
only stores the array in the run's metadata. No context provider reads it, so the model never sees
it. The one reader is the channel replier, which reads `context.channel` on runs that a channel
started. `stream()` is stored too and changes nothing: a run streams when its provider supports
streaming and the run has a conversation to write to, whatever the flag says.

The builder's other options:

| Method | Effect |
|---|---|
| `forUser($user)` / `forActor($actor)` | The person the run acts for. Every tool call is authorized against them. Without one, the current actor is used. |
| `asSystem('label')` | Act as a named system actor. A system actor has no user, so the default `Tool::authorize()` refuses it. |
| `inConversation($conversation)` | Attach the run to a conversation. The input is stored as a user message, and recent messages enter the context. |
| `viaChannel('slack', $participantId)` | Both values enter the session isolation key, so two people in one channel do not share a session. |
| `using('anthropic', 'claude-sonnet-4-5')` | Route this run to a provider and model, ahead of the agent's own default. Give both: a provider with no model is skipped by the router. |
| `onQueue('pandora-interactive')` | Queue the start job on a named queue (`dispatch()` only). |
| `idempotencyKey($key)` | A repeat with the same key returns the run already created, with no second message, no metadata rewrite and no second job. |
| `triggeredBy(TriggerType::Api)` | Record what started the run (default `application`). |
| `autonomous(AutonomyLevel::Suggest)` | Mark the run as unattended at that autonomy level, which clamps mutating tools. Automations use this. The caller clamps to the agent's own level. |


Or inject the runner, which is preferred inside domain services:

```php
final class ResolveSupportRequest
{
    public function __construct(private readonly AgentRunner $agents) {}

    public function handle(User $user, string $message): Run
    {
        return $this->agents->agent('support')->forUser($user)->dispatch($message);
    }
}
```

`run()` executes and waits — correct for console commands, jobs and tests, never for a web request:

```php
$run = Pandora::agent('support')->asSystem('nightly-report')->run('Summarise today.');
echo $run->output;
```

## 3. Watch it

```bash
php artisan queue:work        # performs the run
```

Open `/pandora/chat`, pick the agent, send a message. While the run is active the page polls the
database every `pandora.realtime.poll_interval_ms` (2,500 ms by default). It shows queued → running
→ completed, and if the provider streams, the answer grows with each poll because deltas are written
to the database as they arrive. Reload mid-run and nothing is lost: the database is authoritative.

Reverb is not needed for any of this. By default the packaged layout loads no Laravel Echo client,
so broadcast events do not reach the packaged pages. To make the chat stream live instead, set up
broadcasting in your app (`php artisan install:broadcasting`) and point `PANDORA_UI_VITE` at the Vite
entry that defines `window.Echo`. The answer then appears as it is generated, and polling becomes a
fallback for when Echo is disconnected. See [installation](installation.md#realtime-optional).

`/pandora/runs/{run}` shows the full trace — context construction, model request, model response,
timings, tokens and errors.

## 4. Inspect what happened

```php
$run->state;          // RunState enum
$run->output;         // final answer
$run->iterations;     // loop passes used
$run->input_tokens;   // normalised across providers
$run->steps;          // the ordered, immutable trace
```

## 5. Cancel

```php
Pandora::cancel($run, 'No longer needed.');
```

A run waiting for a human costs nothing while it waits and survives deploys — there is no job in
flight to lose.

## Testing your integration

Never call a paid API from a test. Script the fake provider instead. The agent above is pinned to
`openai`, so a test must route the run to `fake` explicitly. If it does not, the run goes to OpenAI,
and under `Http::preventStrayRequests()` it throws `StrayRequestException` instead:

```php
use Pandora\Providers\Adapters\FakeProvider;
use Pandora\Providers\ProviderManager;

/** @var FakeProvider $provider */
$provider = app(ProviderManager::class)->provider('fake');
$provider->willRespondWith('Order 1234 shipped on Tuesday.');

$run = Pandora::agent('support')
    ->using('fake', 'fake-model')
    ->forUser($user)
    ->run('Where is order 1234?');

expect($run->output)->toBe('Order 1234 shipped on Tuesday.');
```

An agent that pins no model needs no `using()`. It routes to `pandora.providers.default`, which is
`fake` unless `PANDORA_PROVIDER` says otherwise.

`willRequestTools([...])` scripts a model's decision to call a tool. `willThrow()` scripts a provider
failure so you can test your error handling:

```php
use Pandora\Exceptions\Provider\ProviderUnavailable;

$provider->willThrow(new ProviderUnavailable('Down', 'fake'));
```

A failure that allows failover, as `ProviderUnavailable` does, makes the run try the next entry in
the agent's fallback chain. For the agent above that is OpenAI, so the test hits the stray-request
guard again. Test failure handling with an agent whose fallback chain is empty. The run then ends
`failed` with `error_class` set to the scripted exception. A `ProviderRateLimited` is first waited
out and retried on the same model, which really sleeps (`providers.retry.delay_ms`, 500 ms by
default), so it makes a slow test.

## Where to go next

Tools and approvals ([tools](tools.md)), providers, routing and costs ([providers](providers.md)),
memory ([memory](memory.md)), context ([context](context.md)), delegation
([delegation](delegation.md)), automations ([automations](automations.md)), workspaces
([workspaces](workspaces.md)), MCP ([mcp](mcp.md)), messaging channels ([channels](channels.md)),
tenancy ([tenancy](tenancy.md)) and control-center access ([access](access.md)) all ship today. The README's quick start shows the smallest agent that calls a tool, with no API key.
