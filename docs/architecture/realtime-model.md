# Realtime Model

> Status: written in Phase 0; revised 2026-12-05 against the shipped code. The server half
> (events, channels, redaction, coalescing) is built. **The packaged control center does not
> subscribe**: its layout loads no Echo client, and its pages poll the database. Sections 6 and 7
> say what that means; ADR-0011's amendment records it.

## 1. Rule

> **Broadcasts are notifications. The database is the state.**

A client that has missed every broadcast since it connected must, on reload, reconstruct exactly the
correct state from the database alone. Every Livewire component is therefore written to render from
persisted state first; broadcasts only *invalidate* or *append*, they never carry state the database
does not already have.

This rule is what makes the system survive a Reverb restart, a laptop lid closing, a flaky mobile
connection and a deploy — none of which are exotic.

## 2. Channels

| Channel | Authorization |
|---|---|
| `private-pandora.tenant.{tenantId}` | actor belongs to tenant **and** has `pandora.access` |
| `private-pandora.user.{userId}` | actor id matches |
| `private-pandora.conversation.{conversationId}` | `pandora.access`, same tenant, **and** the actor created the conversation or is a participant |
| `private-pandora.run.{runId}` | `pandora.access`, same tenant, and the actor is the run's actor, may access its conversation, or has `pandora.runs.trace.view` |
| `private-pandora.approvals.{userId}` | actor id matches **and** has `pandora.approvals.resolve` |
| `private-pandora.system` | `pandora.settings.manage` |

Every callback re-resolves the tenant server-side. A channel name is never trusted to imply
authorization — the ID in the channel name is an input, not a claim. The `pandora` prefix is
`pandora.realtime.channel_prefix`; the channel routes and the events read it, but the packaged
Livewire listeners hardcode `pandora.` (§7).

## 3. Event DTOs

Immutable, versioned, redacted. Payload shape:

```json
{
  "event": "pandora.run.status_changed",
  "version": 1,
  "occurred_at": "2026-08-05T09:14:22.418Z",
  "correlation_id": "01J...",
  "data": { "run_id": "01J...", "state": "waiting_for_approval", "previous_state": "running" }
}
```

Versioning is explicit so a cached browser asset from a previous deploy degrades predictably rather
than throwing.

Four events ship, all extending `PandoraBroadcastEvent`:

| Event | Name | Channels | Payload (redacted) |
|---|---|---|---|
| `RunStatusChanged` | `pandora.run.status_changed` | run, conversation (if any), tenant (if any) | run id, state, previous state |
| `AssistantDeltaReceived` | `pandora.assistant.delta` | conversation | message id, delta text, sequence |
| `AssistantMessageCompleted` | `pandora.assistant.completed` | conversation | message id |
| `MessageCreated` | `pandora.message.created` | conversation | message id and role — no content |

The Phase 0 design also listed per-tool-call, approval, plan, completion and worker-health events.
None was built: tool cards and approvals are seen by polling, and run completion is a
`RunStatusChanged`. No event carries tool arguments or results at all.

## 4. Never broadcast

- Provider API keys or any credential, in any form.
- System prompts, unless the actor holds `pandora.prompts.view`.
- Raw tool arguments or results for tools above `low` risk — the sanitized projection only.
- Exception traces or internal messages in production; a safe message and an error code.
- Memory contents outside the actor's scope.
- Any field the redaction filter has not passed.

Redaction happens in the base class's `final broadcastWith()`, so no event can serialise a payload
that has not passed through it, and an architecture test asserts every broadcast DTO extends the
redacting base class.

## 5. Delta coalescing

Broadcasting per token would produce thousands of Reverb messages per run. Deltas are buffered in the
streaming job and flushed on whichever comes first:

- 80 ms elapsed, or
- 256 characters accumulated, or
- a tool-call boundary / stream end.

The same buffer is flushed to the message row, so persisted state and broadcast state advance
together. Both thresholds are configurable; both defaults are chosen so that typing feels continuous
while message volume stays roughly two orders of magnitude below per-token.

Each delta carries a monotonic `sequence`. A client detecting a gap does not attempt repair — it
refetches the message from the database. Simple, and correct by construction.

## 6. What the packaged UI does

1. A Livewire component mounts and renders from the database. Always. This alone is a correct UI.
2. The chat, runs and run-detail pages then poll (`wire:poll`, every
   `pandora.realtime.poll_interval_ms`, 2.5 s by default), re-reading the database each time. They
   poll whether or not `pandora.realtime.enabled` is on.
3. `Chat` and `RunDetail` also declare `#[On('echo-private:…')]` listeners that trigger the same
   re-read, but the packaged layout loads no Echo client, so those listeners fire only in a host
   that adds Echo to the page. A broadcast never carries state into a component: it only causes a
   re-read, so a missed or out-of-order delta needs no repair.

**Reverb is optional, and on Pandora's own pages it changes nothing.** With
`pandora.realtime.enabled = false` events are not broadcast at all; with it on, they reach whatever
the host subscribes. The packaged pages are equally correct either way, at polling latency rather
than the ~80 ms the coalescing in §5 is tuned for.

## 7. Livewire integration

- Listeners on `Chat` (conversation channel) and `RunDetail` (run channel) hardcode the `pandora.`
  prefix and ignore `pandora.realtime.channel_prefix`. A host that wires Echo should leave the
  prefix at its default.
- A poll or broadcast re-renders the whole component, not a child subtree. What keeps that cheap is
  bounded queries: the trace is paginated at 50 steps and the chat hydrates at most the newest 50
  messages (`tests/Performance/LongTraceTest.php`, `LargeConversationTest.php`).
- There is no Alpine in the package. A small inline script handles the theme and sidebar toggles,
  with state in `localStorage` that is never a source of truth.
- No Markdown is rendered. Message content is escaped plain text; model output is untrusted content
  and is never injected as HTML.

## 8. Testing

- `Event::fake()` assertions for every state transition.
- Channel authorization tests: a user from tenant A is refused every tenant-B channel.
- Redaction tests: a run with a `critical` tool and a secret-bearing argument broadcasts nothing
  sensitive — asserted against the full serialised payload, not a field list.
- Rule §1 is held by construction rather than by a reconnection test: no component reads state
  from a broadcast payload, so there is nothing a dropped broadcast could leave wrong.
